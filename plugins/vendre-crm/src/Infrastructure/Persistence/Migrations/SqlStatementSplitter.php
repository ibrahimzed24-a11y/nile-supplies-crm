<?php

declare(strict_types=1);

namespace Vendre\Crm\Infrastructure\Persistence\Migrations;

/**
 * Splits a migration file into statements. Shared by the engine
 * MigrationRunner and the WordPress WpMigrationRunner.
 *
 * Removes "-- " and "#" line comments and block comments (MySQL executable
 * comments are kept), and only splits on semicolons outside quotes and
 * backticks. An unterminated quote or comment is an error, never skipped.
 */
final class SqlStatementSplitter
{
    /**
     * @return list<string> statements without comments or the trailing semicolon
     */
    public static function split(string $sql): array
    {
        $out = [];
        $buf = '';
        $len = strlen($sql);
        $line = 1;
        $i = 0;
        while ($i < $len) {
            $c = $sql[$i];
            $n = $i + 1 < $len ? $sql[$i + 1] : '';

            if (($c === '-' && $n === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) || $c === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end;
                continue;
            }

            if ($c === '/' && $n === '*') {
                $end = strpos($sql, '*/', $i + 2);
                if ($end === false) {
                    throw new \InvalidArgumentException(sprintf('Unterminated block comment starting on line %d.', $line));
                }
                $comment = substr($sql, $i, $end + 2 - $i);
                $line += substr_count($comment, "\n");
                $buf .= ($i + 2 < $len && $sql[$i + 2] === '!') ? $comment : ' ';
                $i = $end + 2;
                continue;
            }

            if ($c === "'" || $c === '"' || $c === '`') {
                $j = $i + 1;
                while (true) {
                    if ($j >= $len) {
                        throw new \InvalidArgumentException(sprintf('Unterminated %s quote starting on line %d.', $c, $line));
                    }
                    if ($sql[$j] === '\\' && $c !== '`') {
                        $j += 2;
                        continue;
                    }
                    if ($sql[$j] === $c) {
                        if ($j + 1 < $len && $sql[$j + 1] === $c) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $quoted = substr($sql, $i, $j + 1 - $i);
                $line += substr_count($quoted, "\n");
                $buf .= $quoted;
                $i = $j + 1;
                continue;
            }

            if ($c === ';') {
                if (trim($buf) !== '') {
                    $out[] = trim($buf);
                }
                $buf = '';
                $i++;
                continue;
            }

            if ($c === "\n") {
                $line++;
            }
            $buf .= $c;
            $i++;
        }
        if (trim($buf) !== '') {
            $out[] = trim($buf);
        }
        return $out;
    }
}
