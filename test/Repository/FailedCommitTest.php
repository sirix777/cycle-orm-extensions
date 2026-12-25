<?php

declare(strict_types=1);

namespace Sirix\Cycle\Extension\Test\Repository;

use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\Config\SQLite\FileConnectionConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseManager;
use Cycle\ORM\Factory;
use Cycle\ORM\Mapper\Mapper;
use Cycle\ORM\ORM;
use Cycle\ORM\Schema;
use Cycle\ORM\SchemaInterface;
use PHPUnit\Framework\TestCase;
use Sirix\Cycle\Extension\Exception\RepositoryPersistException;
use Sirix\Cycle\Extension\Test\Repository\Fixture\Item;
use Sirix\Cycle\Extension\Test\Repository\Fixture\ItemRepository;
use Throwable;

/** The foreign key is checked at the COMMIT, so a wrong parent makes the COMMIT fail and not the INSERT. */
final class FailedCommitTest extends TestCase
{
    private const int PARENT = 1;
    private const int NO_PARENT = 99;

    private string $file;
    private DatabaseInterface $database;

    private ItemRepository $repository;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'cycle');
        $manager = new DatabaseManager(new DatabaseConfig([
            'databases' => ['default' => ['connection' => 'sqlite']],
            'connections' => ['sqlite' => new SQLiteDriverConfig(new FileConnectionConfig($this->file), queryCache: false)],
        ]));
        $this->database = $manager->database();
        $this->checkForeignKeys();
        $this->database->execute('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $this->database->execute('INSERT INTO parents VALUES (1)');
        $this->database->execute(
            'CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT UNIQUE,'
            . ' parent INTEGER REFERENCES parents (id) DEFERRABLE INITIALLY DEFERRED)'
        );

        $orm = new ORM(new Factory($manager), new Schema([
            'item' => [
                SchemaInterface::ENTITY => Item::class,
                SchemaInterface::MAPPER => Mapper::class,
                SchemaInterface::REPOSITORY => ItemRepository::class,
                SchemaInterface::DATABASE => 'default',
                SchemaInterface::TABLE => 'items',
                SchemaInterface::PRIMARY_KEY => 'id',
                SchemaInterface::COLUMNS => ['id' => 'id', 'name' => 'name', 'parent' => 'parent'],
                SchemaInterface::TYPECAST => ['id' => 'int', 'parent' => 'int'],
                SchemaInterface::SCHEMA => [],
                SchemaInterface::RELATIONS => [],
            ],
        ]));
        $repository = $orm->getRepository('item');
        self::assertInstanceOf(ItemRepository::class, $repository);
        $this->repository = $repository;
    }

    protected function tearDown(): void
    {
        $this->database->getDriver()->disconnect();
        unlink($this->file);
    }

    public function testSavesAnotherEntityAfterAFailedCommit(): void
    {
        $this->failCommit(new Item('a', self::NO_PARENT));

        $this->repository->persistAndFlush(new Item('b', self::PARENT));

        self::assertSame(['b'], $this->names());
    }

    public function testReallySavesTheSameEntityAfterAFailedCommit(): void
    {
        $item = new Item('a', self::NO_PARENT);
        $this->failCommit($item);

        $item->parent = self::PARENT;
        $this->repository->persistAndFlush($item);

        self::assertSame(['a'], $this->names());
    }

    public function testChangesAStoredEntityAfterAFailedCommit(): void
    {
        $item = new Item('a', self::PARENT);
        $this->repository->persistAndFlush($item);
        $item->name = 'b';
        $item->parent = self::NO_PARENT;
        $this->failCommit($item);

        $loaded = $this->repository->findOne(['id' => $item->id]);
        self::assertInstanceOf(Item::class, $loaded);
        self::assertNotSame($item, $loaded);
        self::assertSame(['a', self::PARENT], [$loaded->name, $loaded->parent]);
        $loaded->name = 'b';
        $this->repository->persistAndFlush($loaded);

        self::assertSame(['b'], $this->names());
        $this->assertNotSaved(new Item('c', self::NO_PARENT));
    }

    public function testKeepsLoadedEntitiesAfterAFailedStatement(): void
    {
        $item = new Item('a', self::PARENT);
        $this->repository->persistAndFlush($item);
        $this->assertNotSaved(new Item('a', self::PARENT));

        $item->name = 'b';
        $this->repository->persistAndFlush($item);

        self::assertSame(['b'], $this->names());
    }

    private function failCommit(Item $item): void
    {
        $this->assertNotSaved($item);
        // SQLite keeps the transaction open, and a new connection ends it. This is the way the changelog describes.
        $this->database->getDriver()->disconnect();
        $this->checkForeignKeys();
    }

    /** A setting of the connection: a new one starts without it. */
    private function checkForeignKeys(): void
    {
        $this->database->execute('PRAGMA foreign_keys = ON');
    }

    private function assertNotSaved(Item $item): void
    {
        try {
            $this->repository->persistAndFlush($item);
        } catch (RepositoryPersistException $e) {
            self::assertInstanceOf(Throwable::class, $e->getPrevious());
            self::assertSame($e->getPrevious()->getMessage(), $e->getMessage());

            return;
        }
        self::fail('The entity was saved.');
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_column($this->database->query('SELECT name FROM items ORDER BY id')->fetchAll(), 'name');
    }
}
