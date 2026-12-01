<?php
declare(strict_types=1);

/** Converts the MySQL migration into SQLite statements so the suite can run without a MySQL server. */
final class SchemaConverter
{
    /** @return string[] statements */
    public static function convert(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        $out = [];
        $indexes = [];
        foreach (preg_split('/;\s*\n/', (string)$sql) as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '') {
                continue;
            }
            if (!preg_match('/^CREATE TABLE (\w+) \((.*)\)\s*ENGINE=/s', $stmt, $m)) {
                $out[] = $stmt;
                continue;
            }
            [$all, $table, $body] = $m;
            $lines = array_map('trim', explode("\n", trim($body)));
            $cols = [];
            $autoCol = null;
            foreach ($lines as $ln) {
                $ln = rtrim($ln, ',');
                if ($ln === '') {
                    continue;
                }
                if (preg_match('/^PRIMARY KEY \(([^)]+)\)$/', $ln, $pk)) {
                    if ($pk[1] === $autoCol) {
                        continue; // handled by the INTEGER PRIMARY KEY AUTOINCREMENT column
                    }
                    $cols[] = 'PRIMARY KEY (' . $pk[1] . ')';
                    continue;
                }
                if (preg_match('/^UNIQUE KEY \w+ \(([^)]+)\)$/', $ln, $u)) {
                    $cols[] = 'UNIQUE (' . $u[1] . ')';
                    continue;
                }
                if (preg_match('/^KEY (\w+) \(([^)]+)\)$/', $ln, $k)) {
                    $indexes[] = "CREATE INDEX {$table}_{$k[1]} ON $table ({$k[2]})";
                    continue;
                }
                if (str_starts_with($ln, 'CONSTRAINT')) {
                    $cols[] = preg_replace('/^CONSTRAINT \w+ /', '', $ln);
                    continue;
                }
                $ln = preg_replace('/ UNSIGNED/', '', $ln);
                $ln = preg_replace('/ENUM\([^)]*\)/', 'TEXT', $ln);
                if (preg_match('/^(\w+) BIGINT NOT NULL AUTO_INCREMENT$/', $ln, $ai)) {
                    $autoCol = $ai[1];
                }
                $ln = preg_replace('/^(\w+) BIGINT NOT NULL AUTO_INCREMENT$/', '$1 INTEGER PRIMARY KEY AUTOINCREMENT', $ln);
                $ln = preg_replace('/\bCHAR\(\d+\)/', 'TEXT', $ln);
                $cols[] = $ln;
            }
            $out[] = "CREATE TABLE $table (\n  " . implode(",\n  ", $cols) . "\n)";
        }
        return array_merge($out, $indexes);
    }
}
