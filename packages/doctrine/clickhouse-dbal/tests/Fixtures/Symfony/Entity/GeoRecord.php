<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Tests\Fixtures\Symfony\Entity;

use ClickHouse\DBAL\Types\ClickHouseTypes;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'dbal_test_symfony_geo_records', options: [
    'engine' => 'MergeTree()',
    'order_by' => ['id'],
])]
class GeoRecord
{
    #[ORM\Id]
    #[ORM\Column(type: ClickHouseTypes::UUID)]
    public string $id;

    #[ORM\Column(type: 'datetime_immutable')]
    public DateTimeImmutable $createdAt;

    /** @var array<string, mixed> */
    #[ORM\Column(type: ClickHouseTypes::JSON)]
    public array $payload;

    /** @var array{0: float, 1: float} */
    #[ORM\Column(type: ClickHouseTypes::POINT)]
    public array $location;
}
