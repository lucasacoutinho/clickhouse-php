<?php

declare(strict_types=1);

namespace ClickHouse\DBAL\Query;

use ClickHouse\DBAL\ClickHouseConnection;
use ClickHouse\DBAL\Support\ClickHouseSql;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\Exception\NotSupported;
use Doctrine\DBAL\Query\Exception\NonUniqueAlias;
use Doctrine\DBAL\Query\Exception\UnknownAlias;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Doctrine\DBAL\Query\ForUpdate\ConflictResolutionMode;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Query\QueryException;
use Doctrine\DBAL\Query\UnionType;
use Doctrine\DBAL\Result;
use Generator;
use InvalidArgumentException;
use LogicException;

/**
 * ClickHouse-aware Doctrine DBAL QueryBuilder.
 *
 * Extends Doctrine\DBAL\Query\QueryBuilder with native ClickHouse clauses
 * (FINAL, SAMPLE, PREWHERE, ARRAY JOIN, ANY/GLOBAL/ASOF joins, WITH FILL,
 * LIMIT BY, FORMAT, SETTINGS, scalar CTEs) and direct streaming execution.
 *
 * @api
 */
class ClickHouseQueryBuilder extends QueryBuilder
{
    /** @var list<string> */
    private const ALLOWED_JOIN_MODIFIERS = [
        'GLOBAL',
        'ANY',
        'ALL',
        'ASOF',
        'SEMI',
        'ANTI',
        'GLOBAL ANY',
        'GLOBAL ALL',
        'GLOBAL ASOF',
        'GLOBAL SEMI',
        'GLOBAL ANTI',
    ];

    /** @var list<string> */
    private const ALLOWED_JOIN_TYPES = ['INNER', 'LEFT', 'RIGHT', 'FULL', 'CROSS'];

    private Connection $chConnection;

    /** @var 'select'|'insert'|'update'|'delete'|'union' */
    private string $chType = 'select';

    private bool $chDistinct = false;

    /** @var list<string> */
    private array $chSelect = [];

    /** @var list<array{table: string, alias: ?string}> */
    private array $chFrom = [];

    /**
     * @var array<string, list<array{
     *     modifier: ?string,
     *     type: string,
     *     table: string,
     *     alias: string,
     *     condition: ?string,
     *     using: ?string,
     * }>>
     */
    private array $chJoins = [];

    private string|CompositeExpression|null $chWhere = null;

    /** @var list<string> */
    private array $chGroupBy = [];

    private string|CompositeExpression|null $chHaving = null;

    /** @var list<string> */
    private array $chOrderBy = [];

    private int $chFirstResult = 0;

    private ?int $chMaxResults = null;

    private bool $chForUpdate = false;

    /** @var list<string> */
    private array $chComments = [];

    /**
     * @var list<array{
     *     kind: 'subquery'|'scalar',
     *     name: string,
     *     expression: string|QueryBuilder,
     *     columns: ?list<string>,
     *     recursive: bool,
     * }>
     */
    private array $chCtes = [];

    private bool $chFinal = false;

    private ?string $chSample = null;

    /** @var list<array{left: bool, expression: string, alias: ?string}> */
    private array $chArrayJoins = [];

    private string|CompositeExpression|null $chPreWhere = null;

    private ?string $chWithFill = null;

    /** @var array{limit: int, columns: non-empty-list<string>, offset: ?int}|null */
    private ?array $chLimitBy = null;

    private ?string $chFormat = null;

    /** @var array<string, bool|float|int|string|null> */
    private array $chSettings = [];

    private ?string $chQueryId = null;

    private bool $hasClickHouseClauses = false;

    public function __construct(Connection $connection)
    {
        parent::__construct($connection);
        $this->chConnection = $connection;
    }

    public function sub(): static
    {
        if ($this->chConnection instanceof ClickHouseConnection) {
            /** @var static $sub */
            $sub = $this->chConnection->createQueryBuilder();

            return $sub;
        }

        /** @var static $sub */
        $sub = new self($this->chConnection);

        return $sub;
    }

    /**
     * Append ClickHouse FINAL modifier after the primary FROM table.
     */
    public function final(bool $enabled = true): static
    {
        $this->chFinal = $enabled;
        if ($enabled) {
            $this->hasClickHouseClauses = true;
        }

        return $this;
    }

    /**
     * Append ClickHouse SAMPLE clause (`SAMPLE k [OFFSET m]`).
     */
    public function sample(int|float $factor, int|float|null $offset = null): static
    {
        if (is_float($factor) && ! is_finite($factor)) {
            throw new InvalidArgumentException('ClickHouse SAMPLE factor must be a finite number.');
        }

        if ($factor <= 0) {
            throw new InvalidArgumentException('ClickHouse SAMPLE factor must be greater than zero.');
        }

        $clause = $this->formatNumericLiteral($factor);

        if ($offset !== null) {
            if (is_float($offset) && ! is_finite($offset)) {
                throw new InvalidArgumentException('ClickHouse SAMPLE offset must be a finite number.');
            }

            if ($offset < 0) {
                throw new InvalidArgumentException('ClickHouse SAMPLE offset must be non-negative.');
            }

            $clause .= ' OFFSET '.$this->formatNumericLiteral($offset);
        }

        $this->chSample = $clause;
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /**
     * Set ClickHouse PREWHERE predicate(s), replacing any existing PREWHERE.
     */
    public function preWhere(
        string|CompositeExpression $predicate,
        string|CompositeExpression ...$predicates,
    ): static {
        $this->chPreWhere = $this->buildPredicate($predicate, ...$predicates);
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /**
     * Append ClickHouse PREWHERE predicate(s) with AND.
     */
    public function andPreWhere(
        string|CompositeExpression $predicate,
        string|CompositeExpression ...$predicates,
    ): static {
        $this->chPreWhere = $this->combinePredicate(
            $this->chPreWhere,
            CompositeExpression::TYPE_AND,
            $predicate,
            ...$predicates,
        );
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /**
     * Append ClickHouse PREWHERE predicate(s) with OR.
     */
    public function orPreWhere(
        string|CompositeExpression $predicate,
        string|CompositeExpression ...$predicates,
    ): static {
        $this->chPreWhere = $this->combinePredicate(
            $this->chPreWhere,
            CompositeExpression::TYPE_OR,
            $predicate,
            ...$predicates,
        );
        $this->hasClickHouseClauses = true;

        return $this;
    }

    public function resetPreWhere(): static
    {
        $this->chPreWhere = null;

        return $this;
    }

    /**
     * Append a ClickHouse `ARRAY JOIN` clause.
     */
    public function arrayJoin(string $expression, ?string $alias = null): static
    {
        return $this->addArrayJoin(false, $expression, $alias);
    }

    /**
     * Append a ClickHouse `LEFT ARRAY JOIN` clause.
     */
    public function leftArrayJoin(string $expression, ?string $alias = null): static
    {
        return $this->addArrayJoin(true, $expression, $alias);
    }

    /**
     * Add a ClickHouse JOIN with strict modifier (`ANY`, `ALL`, `GLOBAL`, `ASOF`, `SEMI`, `ANTI`).
     *
     * @param  string|list<string>|null  $using
     */
    public function joinWithModifier(
        string $modifier,
        string $joinType,
        string $fromAlias,
        string $join,
        string $alias,
        ?string $condition = null,
        string|array|null $using = null,
    ): static {
        $normalizedModifier = strtoupper(preg_replace('/\s+/', ' ', trim($modifier)) ?? '');
        if (! in_array($normalizedModifier, self::ALLOWED_JOIN_MODIFIERS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported ClickHouse JOIN modifier "%s". Allowed: %s.',
                $modifier,
                implode(', ', self::ALLOWED_JOIN_MODIFIERS),
            ));
        }

        $normalizedType = strtoupper(trim($joinType));
        if (! in_array($normalizedType, self::ALLOWED_JOIN_TYPES, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported ClickHouse JOIN type "%s". Allowed: %s.',
                $joinType,
                implode(', ', self::ALLOWED_JOIN_TYPES),
            ));
        }

        if ($condition !== null && $using !== null) {
            throw new InvalidArgumentException('ClickHouse JOIN cannot specify both ON condition and USING columns.');
        }

        $usingSql = $this->formatUsingClause($using);

        $this->chJoins[$fromAlias][] = [
            'modifier' => $normalizedModifier,
            'type' => $normalizedType,
            'table' => $join,
            'alias' => $alias,
            'condition' => $condition,
            'using' => $usingSql,
        ];
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /** @param string|list<string>|null $using */
    public function anyInnerJoin(
        string $fromAlias,
        string $join,
        string $alias,
        ?string $condition = null,
        string|array|null $using = null,
    ): static {
        return $this->joinWithModifier('ANY', 'INNER', $fromAlias, $join, $alias, $condition, $using);
    }

    /** @param string|list<string>|null $using */
    public function anyLeftJoin(
        string $fromAlias,
        string $join,
        string $alias,
        ?string $condition = null,
        string|array|null $using = null,
    ): static {
        return $this->joinWithModifier('ANY', 'LEFT', $fromAlias, $join, $alias, $condition, $using);
    }

    /** @param string|list<string>|null $using */
    public function globalInnerJoin(
        string $fromAlias,
        string $join,
        string $alias,
        ?string $condition = null,
        string|array|null $using = null,
    ): static {
        return $this->joinWithModifier('GLOBAL', 'INNER', $fromAlias, $join, $alias, $condition, $using);
    }

    /** @param string|list<string>|null $using */
    public function globalLeftJoin(
        string $fromAlias,
        string $join,
        string $alias,
        ?string $condition = null,
        string|array|null $using = null,
    ): static {
        return $this->joinWithModifier('GLOBAL', 'LEFT', $fromAlias, $join, $alias, $condition, $using);
    }

    public function asofJoin(
        string $fromAlias,
        string $join,
        string $alias,
        string $condition,
    ): static {
        return $this->joinWithModifier('ASOF', 'INNER', $fromAlias, $join, $alias, $condition);
    }

    public function asofLeftJoin(
        string $fromAlias,
        string $join,
        string $alias,
        string $condition,
    ): static {
        return $this->joinWithModifier('ASOF', 'LEFT', $fromAlias, $join, $alias, $condition);
    }

    /**
     * Add a ClickHouse scalar CTE (`WITH (<expression>) AS <name>`).
     */
    public function withScalar(string $name, string $expression): static
    {
        $validName = ClickHouseSql::token($name, 'CTE name');
        $safeExpr = ClickHouseSql::safeExpression($expression, 'scalar CTE expression');

        $this->chCtes[] = [
            'kind' => 'scalar',
            'name' => $validName,
            'expression' => $safeExpr,
            'columns' => null,
            'recursive' => false,
        ];
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /**
     * Add a ClickHouse `WITH RECURSIVE` subquery CTE.
     *
     * @param  list<string>|null  $columns
     */
    public function withRecursive(string $name, string|QueryBuilder $part, ?array $columns = null): static
    {
        if ($columns === []) {
            throw new InvalidArgumentException('CTE columns list must not be empty.');
        }

        $this->chCtes[] = [
            'kind' => 'subquery',
            'name' => ClickHouseSql::token($name, 'CTE name'),
            'expression' => $part,
            'columns' => $columns,
            'recursive' => true,
        ];
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /**
     * Append ClickHouse `WITH FILL [FROM ...] [TO ...] [STEP ...] [INTERPOLATE (...)]`
     * after `ORDER BY`.
     *
     * @param  array<array-key, string>|null  $interpolate  Either list of column names or map of column => expression
     */
    public function withFill(
        ?string $from = null,
        ?string $to = null,
        ?string $step = null,
        ?array $interpolate = null,
    ): static {
        $clause = 'WITH FILL';

        if ($from !== null) {
            $clause .= ' FROM '.ClickHouseSql::safeExpression($from, 'WITH FILL FROM expression');
        }

        if ($to !== null) {
            $clause .= ' TO '.ClickHouseSql::safeExpression($to, 'WITH FILL TO expression');
        }

        if ($step !== null) {
            $clause .= ' STEP '.ClickHouseSql::safeExpression($step, 'WITH FILL STEP expression');
        }

        if ($interpolate !== null) {
            if ($interpolate === []) {
                $clause .= ' INTERPOLATE ()';
            } else {
                $items = [];
                foreach ($interpolate as $key => $value) {
                    if (is_int($key)) {
                        $items[] = ClickHouseSql::safeExpression($value, 'INTERPOLATE column');
                    } else {
                        $col = ClickHouseSql::safeExpression($key, 'INTERPOLATE column');
                        $expr = ClickHouseSql::safeExpression($value, 'INTERPOLATE expression');
                        $items[] = "{$col} AS {$expr}";
                    }
                }
                $clause .= ' INTERPOLATE ('.implode(', ', $items).')';
            }
        }

        $this->chWithFill = $clause;
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /**
     * Append ClickHouse `LIMIT [offset, ]limit BY col1, col2`.
     *
     * @param  string|list<string>  $columns
     */
    public function limitBy(int $limit, string|array $columns, ?int $offset = null): static
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('ClickHouse LIMIT BY count must be at least 1.');
        }

        if ($offset !== null && $offset < 0) {
            throw new InvalidArgumentException('ClickHouse LIMIT BY offset must be non-negative.');
        }

        $columnList = is_string($columns) ? [$columns] : $columns;
        $safeColumns = [];
        foreach ($columnList as $column) {
            $safeColumns[] = ClickHouseSql::safeExpression($column, 'LIMIT BY column');
        }

        if ($safeColumns === []) {
            throw new InvalidArgumentException('ClickHouse LIMIT BY requires at least one column.');
        }

        $this->chLimitBy = [
            'limit' => $limit,
            'columns' => $safeColumns,
            'offset' => $offset,
        ];
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /**
     * Append ClickHouse `FORMAT <format>` clause.
     */
    public function format(string $format): static
    {
        $this->chFormat = ClickHouseSql::token($format, 'FORMAT name');
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /**
     * Append ClickHouse per-query `SETTINGS key = value` entries.
     *
     * @param  array<string, bool|float|int|string|null>  $settings
     */
    public function settings(array $settings): static
    {
        foreach ($settings as $name => $value) {
            $this->setting($name, $value);
        }

        return $this;
    }

    /**
     * Append a single ClickHouse per-query `SETTINGS` entry.
     */
    public function setting(string $name, bool|float|int|string|null $value): static
    {
        $validName = ClickHouseSql::settingName($name);
        ClickHouseSql::literal($value, "query setting {$validName}");
        $this->chSettings[$validName] = $value;
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /**
     * Attach a ClickHouse query ID to query execution on this builder.
     */
    public function queryId(?string $queryId): static
    {
        $this->chQueryId = $queryId;

        return $this;
    }

    /**
     * Stream this SELECT query as associative arrays using single-block native cursors.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function streamAssociative(?string $queryId = null): Generator
    {
        $connection = $this->requireClickHouseConnection('Streaming queries');

        return $connection->streamAssociative(
            $this->getSQL(),
            $this->getParameters(),
            $this->getParameterTypes(),
            $queryId ?? $this->chQueryId,
        );
    }

    /**
     * Stream this SELECT query as numeric arrays using single-block native cursors.
     *
     * @return Generator<int, list<mixed>>
     */
    public function streamNumeric(?string $queryId = null): Generator
    {
        $connection = $this->requireClickHouseConnection('Streaming queries');

        return $connection->streamNumeric(
            $this->getSQL(),
            $this->getParameters(),
            $this->getParameterTypes(),
            $queryId ?? $this->chQueryId,
        );
    }

    public function executeQuery(): Result
    {
        if ($this->chQueryId !== null) {
            $connection = $this->requireClickHouseConnection('Query ID scoping');

            return $connection->withQueryId(
                $this->chQueryId,
                fn (): Result => parent::executeQuery(),
            );
        }

        return parent::executeQuery();
    }

    public function executeStatement(): int|string
    {
        if ($this->chQueryId !== null) {
            $connection = $this->requireClickHouseConnection('Query ID scoping');

            return $connection->withQueryId(
                $this->chQueryId,
                fn (): int|string => parent::executeStatement(),
            );
        }

        return parent::executeStatement();
    }

    public function getSQL(): string
    {
        if (! $this->hasClickHouseClauses) {
            return parent::getSQL();
        }

        if ($this->chType === 'select') {
            return $this->prependComments($this->buildClickHouseSelectSQL());
        }

        $sql = parent::getSQL();

        if ($this->chType === 'insert' && $this->chSettings !== []) {
            $settingsSql = $this->compileSettingsClause();
            $replaced = preg_replace('/\s+VALUES\s*\(/i', " {$settingsSql} VALUES(", $sql, 1);

            return $replaced ?? $sql;
        }

        if ($this->chType === 'union') {
            if ($this->chFormat !== null) {
                $sql .= ' FORMAT '.$this->chFormat;
            }
            if ($this->chSettings !== []) {
                $sql .= ' '.$this->compileSettingsClause();
            }

            return $sql;
        }

        if ($this->chSettings !== []) {
            $sql .= ' '.$this->compileSettingsClause();
        }

        return $sql;
    }

    // --- Standard QueryBuilder overrides to keep structured state in sync ---

    public function select(string ...$expressions): static
    {
        parent::select(...$expressions);
        $this->chType = 'select';
        $this->chSelect = array_values($expressions);

        return $this;
    }

    public function addSelect(string $expression, string ...$expressions): static
    {
        parent::addSelect($expression, ...$expressions);
        $this->chType = 'select';
        $this->chSelect = array_merge($this->chSelect, [$expression], array_values($expressions));

        return $this;
    }

    public function distinct(bool $distinct = true): static
    {
        parent::distinct($distinct);
        $this->chDistinct = $distinct;

        return $this;
    }

    public function from(string $table, ?string $alias = null): static
    {
        parent::from($table, $alias);
        $this->chFrom[] = ['table' => $table, 'alias' => $alias];

        return $this;
    }

    public function innerJoin(string $fromAlias, string $join, string $alias, ?string $condition = null): static
    {
        parent::innerJoin($fromAlias, $join, $alias, $condition);
        $this->chJoins[$fromAlias][] = [
            'modifier' => null,
            'type' => 'INNER',
            'table' => $join,
            'alias' => $alias,
            'condition' => $condition,
            'using' => null,
        ];

        return $this;
    }

    public function leftJoin(string $fromAlias, string $join, string $alias, ?string $condition = null): static
    {
        parent::leftJoin($fromAlias, $join, $alias, $condition);
        $this->chJoins[$fromAlias][] = [
            'modifier' => null,
            'type' => 'LEFT',
            'table' => $join,
            'alias' => $alias,
            'condition' => $condition,
            'using' => null,
        ];

        return $this;
    }

    public function rightJoin(string $fromAlias, string $join, string $alias, ?string $condition = null): static
    {
        parent::rightJoin($fromAlias, $join, $alias, $condition);
        $this->chJoins[$fromAlias][] = [
            'modifier' => null,
            'type' => 'RIGHT',
            'table' => $join,
            'alias' => $alias,
            'condition' => $condition,
            'using' => null,
        ];

        return $this;
    }

    public function fullJoin(string $fromAlias, string $join, string $alias, ?string $condition = null): static
    {
        parent::fullJoin($fromAlias, $join, $alias, $condition);
        $this->chJoins[$fromAlias][] = [
            'modifier' => null,
            'type' => 'FULL',
            'table' => $join,
            'alias' => $alias,
            'condition' => $condition,
            'using' => null,
        ];

        return $this;
    }

    public function where(
        string|CompositeExpression $predicate,
        string|CompositeExpression ...$predicates,
    ): static {
        parent::where($predicate, ...$predicates);
        $this->chWhere = $this->buildPredicate($predicate, ...$predicates);

        return $this;
    }

    public function andWhere(
        string|CompositeExpression $predicate,
        string|CompositeExpression ...$predicates,
    ): static {
        parent::andWhere($predicate, ...$predicates);
        $this->chWhere = $this->combinePredicate(
            $this->chWhere,
            CompositeExpression::TYPE_AND,
            $predicate,
            ...$predicates,
        );

        return $this;
    }

    public function orWhere(
        string|CompositeExpression $predicate,
        string|CompositeExpression ...$predicates,
    ): static {
        parent::orWhere($predicate, ...$predicates);
        $this->chWhere = $this->combinePredicate(
            $this->chWhere,
            CompositeExpression::TYPE_OR,
            $predicate,
            ...$predicates,
        );

        return $this;
    }

    public function resetWhere(): static
    {
        parent::resetWhere();
        $this->chWhere = null;

        return $this;
    }

    public function groupBy(string $expression, string ...$expressions): static
    {
        parent::groupBy($expression, ...$expressions);
        $this->chGroupBy = array_merge([$expression], array_values($expressions));

        return $this;
    }

    public function addGroupBy(string $expression, string ...$expressions): static
    {
        parent::addGroupBy($expression, ...$expressions);
        $this->chGroupBy = array_merge($this->chGroupBy, [$expression], array_values($expressions));

        return $this;
    }

    public function resetGroupBy(): static
    {
        parent::resetGroupBy();
        $this->chGroupBy = [];

        return $this;
    }

    public function having(
        string|CompositeExpression $predicate,
        string|CompositeExpression ...$predicates,
    ): static {
        parent::having($predicate, ...$predicates);
        $this->chHaving = $this->buildPredicate($predicate, ...$predicates);

        return $this;
    }

    public function andHaving(
        string|CompositeExpression $predicate,
        string|CompositeExpression ...$predicates,
    ): static {
        parent::andHaving($predicate, ...$predicates);
        $this->chHaving = $this->combinePredicate(
            $this->chHaving,
            CompositeExpression::TYPE_AND,
            $predicate,
            ...$predicates,
        );

        return $this;
    }

    public function orHaving(
        string|CompositeExpression $predicate,
        string|CompositeExpression ...$predicates,
    ): static {
        parent::orHaving($predicate, ...$predicates);
        $this->chHaving = $this->combinePredicate(
            $this->chHaving,
            CompositeExpression::TYPE_OR,
            $predicate,
            ...$predicates,
        );

        return $this;
    }

    public function resetHaving(): static
    {
        parent::resetHaving();
        $this->chHaving = null;

        return $this;
    }

    public function orderBy(string $sort, ?string $order = null): static
    {
        parent::orderBy($sort, $order);
        $this->chOrderBy = [$order !== null ? $sort.' '.$order : $sort];

        return $this;
    }

    public function addOrderBy(string $sort, ?string $order = null): static
    {
        parent::addOrderBy($sort, $order);
        $this->chOrderBy[] = $order !== null ? $sort.' '.$order : $sort;

        return $this;
    }

    public function resetOrderBy(): static
    {
        parent::resetOrderBy();
        $this->chOrderBy = [];

        return $this;
    }

    public function setFirstResult(int $firstResult): static
    {
        parent::setFirstResult($firstResult);
        $this->chFirstResult = $firstResult;

        return $this;
    }

    public function setMaxResults(?int $maxResults): static
    {
        parent::setMaxResults($maxResults);
        $this->chMaxResults = $maxResults;

        return $this;
    }

    public function forUpdate(ConflictResolutionMode $conflictResolutionMode = ConflictResolutionMode::ORDINARY): static
    {
        parent::forUpdate($conflictResolutionMode);
        $this->chForUpdate = true;

        return $this;
    }

    /** @param string[]|null $columns */
    public function with(string $name, string|QueryBuilder $part, ?array $columns = null): static
    {
        parent::with($name, $part, $columns);
        $this->chCtes[] = [
            'kind' => 'subquery',
            'name' => $name,
            'expression' => $part,
            'columns' => $columns !== null ? array_values($columns) : null,
            'recursive' => false,
        ];

        return $this;
    }

    public function union(string|QueryBuilder $part): static
    {
        parent::union($part);
        $this->chType = 'union';

        return $this;
    }

    public function addUnion(string|QueryBuilder $part, UnionType $type = UnionType::DISTINCT): static
    {
        parent::addUnion($part, $type);
        $this->chType = 'union';

        return $this;
    }

    public function insert(string $table): static
    {
        parent::insert($table);
        $this->chType = 'insert';

        return $this;
    }

    public function update(string $table): static
    {
        parent::update($table);
        $this->chType = 'update';

        return $this;
    }

    public function delete(string $table): static
    {
        parent::delete($table);
        $this->chType = 'delete';

        return $this;
    }

    public function addComment(string $comment): static
    {
        parent::addComment($comment);
        $this->chComments[] = $comment;

        return $this;
    }

    public function __clone()
    {
        parent::__clone();

        if ($this->chWhere instanceof CompositeExpression) {
            $this->chWhere = clone $this->chWhere;
        }

        if ($this->chHaving instanceof CompositeExpression) {
            $this->chHaving = clone $this->chHaving;
        }

        if ($this->chPreWhere instanceof CompositeExpression) {
            $this->chPreWhere = clone $this->chPreWhere;
        }
    }

    // --- Internal SQL compilation ---

    private function buildClickHouseSelectSQL(): string
    {
        if ($this->chSelect === []) {
            throw new QueryException('No SELECT expressions given. Please use select() or addSelect().');
        }

        if ($this->chForUpdate) {
            throw NotSupported::new('FOR UPDATE');
        }

        $parts = [];

        if ($this->chCtes !== []) {
            $parts[] = $this->compileCtesClause();
        }

        $parts[] = 'SELECT';

        if ($this->chDistinct) {
            $parts[] = 'DISTINCT';
        }

        $parts[] = implode(', ', $this->chSelect);

        if ($this->chFrom !== []) {
            $parts[] = 'FROM '.implode(', ', $this->compileFromClauses());
        }

        foreach ($this->chArrayJoins as $arrayJoin) {
            $keyword = $arrayJoin['left'] ? 'LEFT ARRAY JOIN' : 'ARRAY JOIN';
            $entry = $arrayJoin['expression'];
            if ($arrayJoin['alias'] !== null) {
                $entry .= ' AS '.$arrayJoin['alias'];
            }
            $parts[] = $keyword.' '.$entry;
        }

        if ($this->chPreWhere !== null) {
            $parts[] = 'PREWHERE '.(string) $this->chPreWhere;
        }

        if ($this->chWhere !== null) {
            $parts[] = 'WHERE '.(string) $this->chWhere;
        }

        if ($this->chGroupBy !== []) {
            $parts[] = 'GROUP BY '.implode(', ', $this->chGroupBy);
        }

        if ($this->chHaving !== null) {
            $parts[] = 'HAVING '.(string) $this->chHaving;
        }

        if ($this->chOrderBy !== []) {
            $orderClause = 'ORDER BY '.implode(', ', $this->chOrderBy);
            if ($this->chWithFill !== null) {
                $orderClause .= ' '.$this->chWithFill;
            }
            $parts[] = $orderClause;
        } elseif ($this->chWithFill !== null) {
            throw new InvalidArgumentException('ClickHouse WITH FILL requires an ORDER BY clause.');
        }

        if ($this->chLimitBy !== null) {
            $limitBy = $this->chLimitBy;
            $limitExpr = $limitBy['offset'] !== null
                ? sprintf('%d, %d', $limitBy['offset'], $limitBy['limit'])
                : (string) $limitBy['limit'];
            $parts[] = sprintf('LIMIT %s BY %s', $limitExpr, implode(', ', $limitBy['columns']));
        }

        $sql = implode(' ', $parts);

        if ($this->chMaxResults !== null || $this->chFirstResult > 0) {
            $sql = $this->chConnection->getDatabasePlatform()->modifyLimitQuery(
                $sql,
                $this->chMaxResults,
                $this->chFirstResult,
            );
        }

        if ($this->chFormat !== null) {
            $sql .= ' FORMAT '.$this->chFormat;
        }

        if ($this->chSettings !== []) {
            $sql .= ' '.$this->compileSettingsClause();
        }

        return $sql;
    }

    private function compileCtesClause(): string
    {
        $recursive = false;
        $compiled = [];

        foreach ($this->chCtes as $cte) {
            if ($cte['recursive']) {
                $recursive = true;
            }

            if ($cte['kind'] === 'scalar') {
                $expr = is_string($cte['expression']) ? $cte['expression'] : $cte['expression']->getSQL();
                $compiled[] = sprintf('(%s) AS %s', $expr, $cte['name']);

                continue;
            }

            $query = is_string($cte['expression']) ? $cte['expression'] : $cte['expression']->getSQL();
            $header = $cte['name'];
            if ($cte['columns'] !== null) {
                $header .= '('.implode(', ', $cte['columns']).')';
            }

            $compiled[] = sprintf('%s AS (%s)', $header, $query);
        }

        return ($recursive ? 'WITH RECURSIVE ' : 'WITH ').implode(', ', $compiled);
    }

    /** @return list<string> */
    private function compileFromClauses(): array
    {
        $clauses = [];
        $knownAliases = [];

        foreach ($this->chFrom as $index => $from) {
            if ($from['alias'] === null || $from['alias'] === $from['table']) {
                $tableSql = $from['table'];
                $reference = $from['table'];
            } else {
                $tableSql = $from['table'].' '.$from['alias'];
                $reference = $from['alias'];
            }

            if ($index === 0) {
                if ($this->chFinal) {
                    $tableSql .= ' FINAL';
                }

                if ($this->chSample !== null) {
                    $tableSql .= ' SAMPLE '.$this->chSample;
                }
            }

            $knownAliases[$reference] = true;
            $clauses[] = $tableSql.$this->compileJoinsForAlias($reference, $knownAliases);
        }

        foreach (array_keys($this->chJoins) as $fromAlias) {
            if (! isset($knownAliases[$fromAlias])) {
                throw UnknownAlias::new($fromAlias, array_keys($knownAliases));
            }
        }

        return $clauses;
    }

    /** @param array<string, true> $knownAliases */
    private function compileJoinsForAlias(string $fromAlias, array &$knownAliases): string
    {
        $sql = '';

        if (! isset($this->chJoins[$fromAlias])) {
            return $sql;
        }

        foreach ($this->chJoins[$fromAlias] as $join) {
            if (array_key_exists($join['alias'], $knownAliases)) {
                throw NonUniqueAlias::new($join['alias'], array_keys($knownAliases));
            }

            $prefix = $join['modifier'] !== null
                ? $join['modifier'].' '.$join['type'].' JOIN'
                : $join['type'].' JOIN';

            $sql .= ' '.$prefix.' '.$join['table'].' '.$join['alias'];

            if ($join['condition'] !== null) {
                $sql .= ' ON '.$join['condition'];
            } elseif ($join['using'] !== null) {
                $sql .= ' USING ('.$join['using'].')';
            }

            $knownAliases[$join['alias']] = true;
        }

        foreach ($this->chJoins[$fromAlias] as $join) {
            $sql .= $this->compileJoinsForAlias($join['alias'], $knownAliases);
        }

        return $sql;
    }

    private function compileSettingsClause(): string
    {
        $pairs = [];
        foreach ($this->chSettings as $name => $value) {
            $pairs[] = sprintf('%s = %s', $name, ClickHouseSql::literal($value, "query setting {$name}"));
        }

        return 'SETTINGS '.implode(', ', $pairs);
    }

    private function prependComments(string $sql): string
    {
        if ($this->chComments === []) {
            return $sql;
        }

        $lines = [];
        foreach ($this->chComments as $comment) {
            foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $comment)) as $line) {
                $lines[] = '-- '.$line;
            }
        }

        return implode("\n", $lines)."\n\n".$sql;
    }

    private function addArrayJoin(bool $left, string $expression, ?string $alias): static
    {
        $safeExpr = ClickHouseSql::safeExpression($expression, 'ARRAY JOIN expression');
        $safeAlias = $alias !== null ? ClickHouseSql::quoteIdentifier($alias, 'ARRAY JOIN alias') : null;

        $this->chArrayJoins[] = [
            'left' => $left,
            'expression' => $safeExpr,
            'alias' => $safeAlias,
        ];
        $this->hasClickHouseClauses = true;

        return $this;
    }

    /** @param string|list<string>|null $using */
    private function formatUsingClause(string|array|null $using): ?string
    {
        if ($using === null) {
            return null;
        }

        $columns = is_string($using) ? [$using] : $using;
        if ($columns === []) {
            throw new InvalidArgumentException('ClickHouse JOIN USING requires at least one column.');
        }

        $safe = [];
        foreach ($columns as $column) {
            $safe[] = ClickHouseSql::safeExpression($column, 'JOIN USING column');
        }

        return implode(', ', $safe);
    }

    private function formatNumericLiteral(int|float $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return rtrim(rtrim(sprintf('%.12F', $value), '0'), '.');
    }

    private function buildPredicate(
        string|CompositeExpression $predicate,
        string|CompositeExpression ...$predicates,
    ): string|CompositeExpression {
        if ($predicates === []) {
            return $predicate;
        }

        return CompositeExpression::and($predicate, ...$predicates);
    }

    private function combinePredicate(
        string|CompositeExpression|null $current,
        string $type,
        string|CompositeExpression ...$predicates,
    ): string|CompositeExpression {
        if ($current instanceof CompositeExpression && $current->getType() === $type) {
            return $current->with(...$predicates);
        }

        $parts = array_values($predicates);

        if ($current !== null) {
            array_unshift($parts, $current);
        } elseif (count($parts) === 1) {
            return $parts[0];
        }

        return $type === CompositeExpression::TYPE_OR
            ? CompositeExpression::or(...$parts)
            : CompositeExpression::and(...$parts);
    }

    private function requireClickHouseConnection(string $feature): ClickHouseConnection
    {
        if (! $this->chConnection instanceof ClickHouseConnection) {
            throw new LogicException(sprintf(
                '%s on ClickHouseQueryBuilder requires wrapperClass %s.',
                $feature,
                ClickHouseConnection::class,
            ));
        }

        return $this->chConnection;
    }
}
