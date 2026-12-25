<?php

declare(strict_types=1);

namespace Sirix\Cycle\Extension\Test\Repository\Fixture;

use Ramsey\Uuid\UuidInterface;
use Sirix\Cycle\Extension\Domain\Contract\EntityInterface;

class Item implements EntityInterface
{
    public ?int $id = null;

    public function __construct(public string $name, public int $parent) {}

    public function getIdentifier(): ?int
    {
        return $this->id;
    }

    public function setIdentifier(int|UuidInterface $identifier): void
    {
        $this->id = (int) (string) $identifier;
    }
}
