<?php

namespace StoneScriptPHP\Tenancy;

use PDO;
use PDOStatement;

/**
 * Tenant-Aware Query Builder
 *
 * For shared database multi-tenancy strategy where all tenants share the same database
 * but are isolated using a tenant_id column.
 *
 * Automatically adds tenant_id filtering to all queries to ensure data isolation.
 *
 * Usage:
 *   $builder = new TenantQueryBuilder($pdo, 'products');
 *   $products = $builder->all(); // SELECT * FROM products WHERE tenant_id = ?
 *   $product = $builder->find(123); // SELECT * FROM products WHERE (id = ?) AND tenant_id = ?
 *
 * Isolation rules (all enforced, whatever the caller passes):
 *   - With autoFilter on, every read, update and delete carries "tenant_id = <current tenant>", taken from
 *     TenantContext at the moment the query runs (a reused builder follows a tenant switch).
 *   - The caller's conditions are wrapped in parentheses before the tenant condition is added.
 *   - Column names, operators, SELECT columns and ORDER BY must be plain identifiers / allowlisted operators;
 *     anything else (expressions, subqueries, quotes, OR) throws InvalidArgumentException. Values are always bound.
 *   - insert()/update() cannot write another tenant's id into the tenant column (any spelling of it).
 *
 * @deprecated since 16.2.2, removed in 17.0. Building SQL in PHP on a raw PDO connection bypasses the framework's
 *             single database API. Put the query in a PostgreSQL function that takes the tenant id as a parameter
 *             and call it with Database::fn('fn_name', [$tenantId, ...]).
 */
class TenantQueryBuilder
{
    /** Comparison operators accepted by where(). */
    private const OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE', 'ILIKE', 'NOT ILIKE'];

    /** A column or table name, optionally qualified: name or table.name ("D": $ must not match before a final newline) */
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D';

    /** The tenant column itself: a bare name */
    private const BARE_IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    /** A SELECT item: *, table.*, column, table.column, each optionally "AS alias" */
    private const SELECT_ITEM = '/^(\*|[A-Za-z_][A-Za-z0-9_]*\.\*|[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?)(\s+AS\s+[A-Za-z_][A-Za-z0-9_]*)?$/Di';

    /**
     * WHERE clauses (each one built from a validated identifier, an allowlisted operator and placeholders)
     */
    private array $where = [];

    /**
     * Bound parameters for $where
     */
    private array $bindings = [];

    /**
     * SELECT columns
     */
    private array $select = ['*'];

    /**
     * ORDER BY clause
     */
    private ?string $orderBy = null;

    /**
     * LIMIT clause
     */
    private ?int $limit = null;

    /**
     * OFFSET clause
     */
    private ?int $offset = null;

    /**
     * Create a new TenantQueryBuilder
     *
     * @param PDO $db Database connection
     * @param string $table Table name
     * @param bool $autoFilter Automatically add tenant_id filter (default: true)
     * @param string $tenantColumn Column name for tenant ID (default: 'tenant_id')
     */
    public function __construct(
        private PDO $db,
        private string $table,
        private bool $autoFilter = true,
        private string $tenantColumn = 'tenant_id'
    ) {
        @trigger_error(
            'TenantQueryBuilder is deprecated since 16.2.2 and removed in 17.0: move the query into a PostgreSQL '
            . 'function and call it with Database::fn().',
            E_USER_DEPRECATED
        );
        self::assertIdentifier($table, 'table');
        if (!preg_match(self::BARE_IDENTIFIER, $tenantColumn)) {
            throw new \InvalidArgumentException('Invalid tenant column name: a bare column name is required');
        }
    }

    /**
     * Set SELECT columns
     *
     * @param array|string $columns Plain column names (optionally table-qualified or "AS alias"), or *
     * @return self
     */
    public function select(array|string $columns): self
    {
        $columns = is_array($columns) ? $columns : [$columns];
        foreach ($columns as $column) {
            if (!is_string($column) || !preg_match(self::SELECT_ITEM, trim($column))) {
                throw new \InvalidArgumentException('Invalid select column: only plain column names are allowed');
            }
        }
        $this->select = array_map('trim', $columns);
        return $this;
    }

    /**
     * Add WHERE condition
     *
     * @param string|array $column Column name or associative array of conditions
     * @param mixed $operator Operator or value if using = operator
     * @param mixed $value Value (optional if operator is the value)
     * @return self
     */
    public function where(string|array $column, mixed $operator = null, mixed $value = null): self
    {
        // Handle associative array
        if (is_array($column)) {
            foreach ($column as $col => $val) {
                $this->where((string) $col, '=', $val);
            }
            return $this;
        }

        // Handle two-parameter form: where('column', 'value')
        if ($value === null) {
            $value = $operator;
            $operator = '=';
        }

        self::assertIdentifier($column, 'column');
        $op = is_string($operator) ? strtoupper(trim($operator)) : '';
        if (!in_array($op, self::OPERATORS, true)) {
            throw new \InvalidArgumentException('Invalid operator: allowed are ' . implode(', ', self::OPERATORS));
        }

        $this->where[] = "{$column} {$op} ?";
        $this->bindings[] = $value;

        return $this;
    }

    /**
     * Add WHERE IN condition
     *
     * @param string $column
     * @param array $values
     * @return self
     */
    public function whereIn(string $column, array $values): self
    {
        self::assertIdentifier($column, 'column');

        if (empty($values)) {
            // Empty IN clause would fail, so add impossible condition
            $this->where[] = '1 = 0';
            return $this;
        }

        $placeholders = implode(',', array_fill(0, count($values), '?'));
        $this->where[] = "{$column} IN ({$placeholders})";
        $this->bindings = array_merge($this->bindings, array_values($values));

        return $this;
    }

    /**
     * Add ORDER BY clause
     *
     * @param string $column
     * @param string $direction 'ASC' or 'DESC'
     * @return self
     */
    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        self::assertIdentifier($column, 'order by column');
        $direction = strtoupper($direction);
        if (!in_array($direction, ['ASC', 'DESC'])) {
            throw new \InvalidArgumentException("Invalid order direction: {$direction}");
        }

        $this->orderBy = "{$column} {$direction}";
        return $this;
    }

    /**
     * Set LIMIT
     *
     * @param int $limit
     * @return self
     */
    public function limit(int $limit): self
    {
        $this->limit = $limit;
        return $this;
    }

    /**
     * Set OFFSET
     *
     * @param int $offset
     * @return self
     */
    public function offset(int $offset): self
    {
        $this->offset = $offset;
        return $this;
    }

    /**
     * Get all records
     *
     * @return array
     */
    public function all(): array
    {
        return $this->get();
    }

    /**
     * Execute query and get results
     *
     * @return array
     */
    public function get(): array
    {
        [$sql, $bindings] = $this->buildSelectSql($this->select, $this->limit, $this->offset, true);

        return $this->execute($sql, $bindings)->fetchAll();
    }

    /**
     * Get first record
     *
     * @return array|null
     */
    public function first(): ?array
    {
        [$sql, $bindings] = $this->buildSelectSql($this->select, 1, $this->offset, true);
        $results = $this->execute($sql, $bindings)->fetchAll();

        return $results[0] ?? null;
    }

    /**
     * Find record by ID
     *
     * @param int $id
     * @return array|null
     */
    public function find(int $id): ?array
    {
        return $this->where('id', $id)->first();
    }

    /**
     * Insert new record
     *
     * @param array $data Associative array of column => value
     * @return int Last insert ID
     */
    public function insert(array $data): int
    {
        foreach (array_keys($data) as $column) {
            self::assertIdentifier((string) $column, 'column');
        }

        // The tenant column always gets the current tenant (any spelling the caller used is dropped)
        if ($this->autoFilter) {
            $tenantId = $this->currentTenantId();
            $data = $this->withoutTenantColumn($data);
            $data[$this->tenantColumn] = $tenantId;
        }

        $columns = array_keys($data);
        $placeholders = array_fill(0, count($data), '?');

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->table,
            implode(', ', $columns),
            implode(', ', $placeholders)
        );

        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_values($data));

        return (int) $this->db->lastInsertId();
    }

    /**
     * Update records
     *
     * @param array $data Associative array of column => value
     * @return int Number of affected rows
     */
    public function update(array $data): int
    {
        foreach (array_keys($data) as $column) {
            self::assertIdentifier((string) $column, 'column');
        }

        // A row must never be moved to another tenant: pin the tenant column, as insert() does
        if ($this->autoFilter) {
            $before = count($data);
            $data = $this->withoutTenantColumn($data);
            if (count($data) !== $before) {
                $data[$this->tenantColumn] = $this->currentTenantId();
            }
        }

        [$whereSql, $whereBindings] = $this->buildConditions();

        if ($whereSql === '') {
            throw new \RuntimeException('Cannot update without WHERE clause. Use where() to specify conditions.');
        }

        if (empty($data)) {
            return 0;
        }

        $setClauses = [];
        $values = [];

        foreach ($data as $column => $value) {
            $setClauses[] = "{$column} = ?";
            $values[] = $value;
        }

        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s',
            $this->table,
            implode(', ', $setClauses),
            $whereSql
        );

        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_merge($values, $whereBindings));

        return $stmt->rowCount();
    }

    /**
     * Delete records
     *
     * @return int Number of affected rows
     */
    public function delete(): int
    {
        [$whereSql, $whereBindings] = $this->buildConditions();

        if ($whereSql === '') {
            throw new \RuntimeException('Cannot delete without WHERE clause. Use where() to specify conditions.');
        }

        $sql = sprintf(
            'DELETE FROM %s WHERE %s',
            $this->table,
            $whereSql
        );

        return $this->execute($sql, $whereBindings)->rowCount();
    }

    /**
     * Get count of records
     *
     * @return int
     */
    public function count(): int
    {
        [$sql, $bindings] = $this->buildSelectSql(['COUNT(*) AS count'], null, null, false);
        $row = $this->execute($sql, $bindings)->fetch(PDO::FETCH_ASSOC);

        return (int) ($row['count'] ?? 0);
    }

    /**
     * Check if any records exist
     *
     * @return bool
     */
    public function exists(): bool
    {
        return $this->count() > 0;
    }

    /**
     * Build the WHERE expression for one query: the caller's conditions in parentheses, then the tenant
     * condition read from TenantContext now. Nothing is stored, so a reused builder never keeps a stale tenant.
     *
     * @return array{0: string, 1: array}
     */
    private function buildConditions(): array
    {
        $parts = [];
        $bindings = [];

        if (!empty($this->where)) {
            $parts[] = '(' . implode(' AND ', $this->where) . ')';
            $bindings = $this->bindings;
        }

        if ($this->autoFilter) {
            $parts[] = "{$this->tenantColumn} = ?";
            $bindings[] = $this->currentTenantId();
        }

        return [implode(' AND ', $parts), $bindings];
    }

    /**
     * Build SELECT SQL
     *
     * @return array{0: string, 1: array}
     */
    private function buildSelectSql(array $select, ?int $limit, ?int $offset, bool $withOrder): array
    {
        [$whereSql, $bindings] = $this->buildConditions();

        $sql = sprintf(
            'SELECT %s FROM %s',
            implode(', ', $select),
            $this->table
        );

        if ($whereSql !== '') {
            $sql .= ' WHERE ' . $whereSql;
        }

        if ($withOrder && $this->orderBy) {
            $sql .= ' ORDER BY ' . $this->orderBy;
        }

        if ($limit !== null) {
            $sql .= ' LIMIT ' . $limit;
        }

        if ($offset !== null) {
            $sql .= ' OFFSET ' . $offset;
        }

        return [$sql, $bindings];
    }

    /**
     * The current tenant id; refuses when no tenant is set (fail closed)
     */
    private function currentTenantId(): mixed
    {
        $id = TenantContext::check() ? TenantContext::id() : null;
        if ($id === null || $id === '') {
            throw new \RuntimeException(
                'Tenant context not set. Ensure TenantMiddleware is applied or disable autoFilter.'
            );
        }

        return $id;
    }

    /**
     * Drop every key that names the tenant column (any case, optionally table-qualified)
     */
    private function withoutTenantColumn(array $data): array
    {
        $tenant = strtolower($this->tenantColumn);
        foreach (array_keys($data) as $column) {
            $parts = explode('.', strtolower((string) $column));
            if (end($parts) === $tenant) {
                unset($data[$column]);
            }
        }
        return $data;
    }

    private static function assertIdentifier(string $name, string $what): void
    {
        if (!preg_match(self::IDENTIFIER, $name)) {
            throw new \InvalidArgumentException("Invalid {$what} name: only letters, digits and _ (optionally table.column) are allowed");
        }
    }

    /**
     * Execute prepared statement
     *
     * @param string $sql
     * @param array $bindings
     * @return PDOStatement
     */
    private function execute(string $sql, array $bindings): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($bindings);

        return $stmt;
    }

    /**
     * Begin transaction
     *
     * @return bool
     */
    public function beginTransaction(): bool
    {
        return $this->db->beginTransaction();
    }

    /**
     * Commit transaction
     *
     * @return bool
     */
    public function commit(): bool
    {
        return $this->db->commit();
    }

    /**
     * Rollback transaction
     *
     * @return bool
     */
    public function rollback(): bool
    {
        return $this->db->rollBack();
    }
}
