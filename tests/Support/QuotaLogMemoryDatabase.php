<?php

declare(strict_types=1);

namespace Spamtroll\Joomla\Tests\Support;

use Joomla\Database\DatabaseInterface;

/**
 * In-memory double for the quota-accounting queries issued by
 * {@see \Joomla\Plugin\System\Spamtroll\Service\Scanner}.
 *
 * It stores `#__spamtroll_log` rows as plain arrays and honours the
 * verb/columns/values/where structure captured by {@see QueryStub}, so a
 * test can assert which tables a code path touches. It deliberately models
 * the one property the real database gives us for free: each `execute()`
 * of an INSERT lands atomically, so a re-entrant write fired from
 * `$onBeforeInsert` (simulating a concurrent request that slips in
 * mid-write) cannot corrupt or lose either row.
 */
final class QuotaLogMemoryDatabase implements DatabaseInterface
{
    /** @var array<int, array<string, string>> */
    public array $logRows = [];

    /**
     * Stands in for the shared `#__extensions` params row. The quota path
     * must never read or write it; tests mutate it directly to simulate a
     * concurrent admin config save.
     */
    public string $extensionParamsJson = '{}';

    /** @var array<int, string> */
    public array $statements = [];

    /** @var callable|null Hook fired once, just before the next INSERT lands. */
    public $onBeforeInsert = null;

    /** Makes every retention query (MIN lookup and DELETE) blow up. */
    public bool $failRetention = false;

    private ?QueryStub $pending = null;

    public function getQuery(bool $new = false): QueryStub
    {
        unset($new);
        return new QueryStub();
    }

    public function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    public function quoteName(string $name): string
    {
        return '`' . str_replace('`', '', $name) . '`';
    }

    public function setQuery(mixed $query): self
    {
        $this->pending = $query instanceof QueryStub ? $query : null;
        $this->statements[] = (string) $query;
        return $this;
    }

    public function execute(): bool
    {
        $query = $this->pending;
        $this->pending = null;

        if ($query instanceof QueryStub
            && $query->getVerb() === 'INSERT'
            && str_contains($query->getTable(), 'spamtroll_log')
        ) {
            $hook = $this->onBeforeInsert;
            $this->onBeforeInsert = null;
            if ($hook !== null) {
                $hook();
            }
            $this->logRows[] = self::combineColumnsAndValues($query);
        }

        if ($query instanceof QueryStub && $query->getVerb() === 'DELETE') {
            if ($this->failRetention) {
                throw new \RuntimeException('delete failed');
            }
            foreach ($query->getWhere() as $clause) {
                if (preg_match("/`created`\\s*<\\s*'([^']*)'/", $clause, $matches) === 1) {
                    $this->logRows = array_values(array_filter(
                        $this->logRows,
                        static fn (array $row): bool => strcmp($row['created'] ?? '', $matches[1]) >= 0
                    ));
                }
            }
        }

        return true;
    }

    /**
     * Answers the retention lookup: the oldest `created` value, or null.
     */
    public function loadResult(): ?string
    {
        $this->pending = null;

        if ($this->failRetention) {
            throw new \RuntimeException('select failed');
        }

        $created = array_column($this->logRows, 'created');

        return $created === [] ? null : min($created);
    }

    /**
     * Answers the quota-stats SELECT: filters stored rows by the status
     * equality and created lower bound found in the WHERE clauses.
     *
     * @return array<int, array<string, string>>
     */
    public function loadAssocList(): array
    {
        $query = $this->pending;
        $this->pending = null;

        if (!$query instanceof QueryStub || $query->getVerb() !== 'SELECT') {
            return [];
        }

        $status = null;
        $since = null;
        foreach ($query->getWhere() as $clause) {
            if (preg_match("/`status`\\s*=\\s*'((?:[^']|'')*)'/", $clause, $matches) === 1) {
                $status = str_replace("''", "'", $matches[1]);
            }
            if (preg_match("/`created`\\s*>=\\s*'((?:[^']|'')*)'/", $clause, $matches) === 1) {
                $since = str_replace("''", "'", $matches[1]);
            }
        }

        $out = [];
        foreach ($this->logRows as $row) {
            if ($status !== null && ($row['status'] ?? null) !== $status) {
                continue;
            }
            if ($since !== null && strcmp($row['created'] ?? '', $since) < 0) {
                continue;
            }
            $out[] = [
                'created' => $row['created'] ?? '',
                'symbols' => $row['symbols'] ?? '',
            ];
        }

        // Mirror the query's ORDER BY created ASC, id ASC: oldest first,
        // insertion order breaking same-second ties (usort is stable).
        usort($out, static fn (array $a, array $b): int => strcmp($a['created'], $b['created']));

        return $out;
    }

    public function getAffectedRows(): int
    {
        return 1;
    }

    /**
     * @return array<string, string>
     */
    private static function combineColumnsAndValues(QueryStub $query): array
    {
        $columns = array_map(
            static fn (string $column): string => trim($column, "` \t\n\r\0\x0B"),
            $query->getColumns()
        );
        $values = $query->getValues() === [] ? [] : self::splitValues($query->getValues()[0]);

        $row = [];
        foreach ($columns as $index => $column) {
            $row[$column] = self::unquote($values[$index] ?? '');
        }
        return $row;
    }

    /**
     * Splits a VALUES list on top-level commas, honouring single-quoted
     * strings with '' escapes.
     *
     * @return array<int, string>
     */
    private static function splitValues(string $values): array
    {
        $parts = [];
        $current = '';
        $inQuote = false;
        $length = strlen($values);
        for ($i = 0; $i < $length; $i++) {
            $char = $values[$i];
            if ($inQuote) {
                if ($char === "'") {
                    if (($values[$i + 1] ?? '') === "'") {
                        $current .= "''";
                        $i++;
                    } else {
                        $inQuote = false;
                        $current .= $char;
                    }
                } else {
                    $current .= $char;
                }
            } elseif ($char === "'") {
                $inQuote = true;
                $current .= $char;
            } elseif ($char === ',') {
                $parts[] = trim($current);
                $current = '';
            } else {
                $current .= $char;
            }
        }
        $parts[] = trim($current);
        return $parts;
    }

    private static function unquote(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === "'" && $value[-1] === "'") {
            return str_replace("''", "'", substr($value, 1, -1));
        }
        return $value;
    }
}
