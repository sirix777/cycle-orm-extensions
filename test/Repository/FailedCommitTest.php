<?php

declare(strict_types=1);

namespace Sirix\Cycle\Extension\Test\Repository;

use Cycle\Database\Config\DatabaseConfig;
use Cycle\Database\Config\SQLite\MemoryConnectionConfig;
use Cycle\Database\Config\SQLiteDriverConfig;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseManager;
use Cycle\ORM\Factory;
use Cycle\ORM\Mapper\Mapper;
use Cycle\ORM\ORM;
use Cycle\ORM\Schema;
use Cycle\ORM\SchemaInterface;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Sirix\Cycle\Extension\Exception\RepositoryPersistException;
use Sirix\Cycle\Extension\Test\Repository\Fixture\Item;
use Sirix\Cycle\Extension\Test\Repository\Fixture\ItemRepository;
use Throwable;

/** The foreign key is checked at the COMMIT, so a wrong parent makes the COMMIT fail and not the INSERT. */
final class FailedCommitTest extends TestCase
{
    private const int PARENT = 1;
    private const int NO_PARENT = 99;

    private DatabaseInterface $database;

    private ItemRepository $repository;

    protected function setUp(): void
    {
        $manager = new DatabaseManager(new DatabaseConfig([
            'databases' => ['default' => ['connection' => 'sqlite']],
            'connections' => ['sqlite' => new SQLiteDriverConfig(new MemoryConnectionConfig(), queryCache: false)],
        ]));
        $this->database = $manager->database();
        $this->database->execute('PRAGMA foreign_keys = ON');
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
        // SQLite keeps the transaction open. Through PDO, because before PHP 8.4 it does not notice a ROLLBACK in SQL.
        $driver = $this->database->getDriver();
        $pdo = (new ReflectionMethod($driver, 'getPDO'))->invoke($driver);
        self::assertInstanceOf(PDO::class, $pdo);
        $pdo->rollBack();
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
