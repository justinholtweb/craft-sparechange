<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Database;

use Closure;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB as LaravelDb;

/**
 * Craft 5's `Sql::insert()` and `Sql::update()` filled in `dateCreated`, `dateUpdated` and `uid`;
 * Laravel's builder doesn't. Every write to a Spare Change table goes through here so none is
 * left to a NOT NULL error, and every ledger update still bumps `dateUpdated`.
 *
 * `update()` returns the rows changed, which is how the ledger knows it was the request that made
 * a transition. Every conditional update changes the status column, so a matched row is a changed
 * row on MySQL too.
 */
final class Sql
{
    /** Tables with dateCreated, dateUpdated and uid. */
    private const STAMPED = [
        Tables::SUBSCRIPTIONS, Tables::WEBHOOKS, Tables::RECEIPT_COUNTERS, Tables::PORTAL_TOKENS,
        Tables::GATEWAY_CACHE,
    ];

    /** Element tables: dateCreated and dateUpdated, no uid (the element has it). */
    private const DATED = [Tables::DONATIONS, Tables::DONORS, Tables::CAMPAIGNS];

    /** Append-only: dateCreated and uid. */
    private const CREATED_ONLY = [Tables::DONATION_EVENTS];

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function stamp(string $table, array $row): array
    {
        $now = self::now();

        if (in_array($table, self::STAMPED, true) || in_array($table, self::DATED, true) || in_array($table, self::CREATED_ONLY, true)) {
            $row['dateCreated'] ??= $now;
        }

        if (in_array($table, self::STAMPED, true) || in_array($table, self::DATED, true)) {
            $row['dateUpdated'] ??= $now;
        }

        if (in_array($table, self::STAMPED, true) || in_array($table, self::CREATED_ONLY, true)) {
            $row['uid'] ??= (string) Str::uuid();
        }

        return $row;
    }

    /** @param array<string, mixed> $row */
    public static function insert(string $table, array $row): bool
    {
        return LaravelDb::table($table)->insert(self::stamp($table, $row));
    }

    /** @param array<string, mixed> $row */
    public static function insertGetId(string $table, array $row): int
    {
        return (int) LaravelDb::table($table)->insertGetId(self::stamp($table, $row));
    }

    /**
     * Updates the rows `$where` matches and returns how many changed.
     *
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>|Closure(Builder): mixed  $where  column => value (a list means IN, null means IS NULL), or a closure
     */
    public static function update(string $table, array $columns, array|Closure $where, bool $touch = true): int
    {
        if ($touch && (in_array($table, self::STAMPED, true) || in_array($table, self::DATED, true))) {
            $columns['dateUpdated'] ??= self::now();
        }

        $query = LaravelDb::table($table);

        if ($where instanceof Closure) {
            $where($query);
        } else {
            self::applyWhere($query, $where);
        }

        return $query->update($columns);
    }

    /**
     * Deletes the rows `$where` matches and returns how many went.
     *
     * @param  array<string, mixed>|Closure(Builder): mixed  $where
     */
    public static function delete(string $table, array|Closure $where): int
    {
        $query = LaravelDb::table($table);

        $where instanceof Closure ? $where($query) : self::applyWhere($query, $where);

        return $query->delete();
    }

    /** A column name quoted for the connection's grammar, for raw expressions. */
    public static function column(string $name): string
    {
        return LaravelDb::getQueryGrammar()->wrap($name);
    }

    /** @param array<string, mixed> $where */
    public static function applyWhere(Builder $query, array $where): Builder
    {
        foreach ($where as $column => $value) {
            match (true) {
                $value === null => $query->whereNull($column),
                is_array($value) => $query->whereIn($column, $value),
                default => $query->where($column, $value),
            };
        }

        return $query;
    }

    public static function date(?DateTimeInterface $date): ?string
    {
        return Query::prepareDateForDb($date);
    }

    public static function now(): string
    {
        return (string) Query::prepareDateForDb(now());
    }
}
