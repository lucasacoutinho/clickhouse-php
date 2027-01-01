<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Fixtures\Symfony\Entity;

use ClickHouse\DBAL\Types\ClickHouseTypes;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'dbal_test_symfony_events', options: [
    'engine' => 'MergeTree()',
    'partition_by' => 'toYYYYMM(occurred_at)',
    'order_by' => ['site_id', 'occurred_at', 'id'],
])]
class Event
{
    #[ORM\Id]
    #[ORM\Column(type: ClickHouseTypes::UUID)]
    public string $id;

    #[ORM\Column(name: 'site_id', type: ClickHouseTypes::UINT64)]
    public int|string $siteId;

    #[ORM\Column(type: 'string')]
    public string $path;

    #[ORM\Column(name: 'occurred_at', type: ClickHouseTypes::DATETIME64, precision: 3)]
    public DateTimeImmutable $occurredAt;
}
