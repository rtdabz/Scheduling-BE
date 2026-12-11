<?php

namespace App\Support;

use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class DemoDatabase
{
    public const CONNECTION = 'demo';

    /** @return array{database: string, username: string, password: string} */
    public static function configuration(): array
    {
        $demo = config('database.connections.demo');

        if (! config('demo.enabled') || ! is_array($demo) || ($demo['driver'] ?? null) !== 'mysql'
            || ! preg_match('/\A[A-Za-z0-9_]+\z/', (string) ($demo['database'] ?? ''))
            || ! preg_match('/\A[A-Za-z0-9_]+\z/', (string) ($demo['username'] ?? ''))
            || ! is_string($demo['password'] ?? null) || $demo['password'] === '') {
            throw new RuntimeException('Enable the demo and configure its dedicated MySQL database and credentials.');
        }

        // Resolve DB_URL as Laravel does before comparing database names and credentials.
        foreach (config('database.connections') as $name => $connection) {
            if ($name === self::CONNECTION || ! in_array($connection['driver'] ?? null, ['mysql', 'mariadb'], true)) {
                continue;
            }

            $regular = (new ConfigurationUrlParser)->parseConfiguration($connection);
            foreach ([$regular, ...array_values(array_intersect_key($regular, ['read' => true, 'write' => true]))] as $target) {
                if (strcasecmp($demo['database'], (string) ($target['database'] ?? '')) === 0
                    || strcasecmp($demo['username'], (string) ($target['username'] ?? '')) === 0
                    || $demo['password'] === ($target['password'] ?? null)) {
                    throw new RuntimeException('The demo database name, user, and password must differ from production.');
                }
            }
        }

        return $demo;
    }

    public static function verify(): void
    {
        $demo = self::configuration();

        try {
            $connection = DB::connection(self::CONNECTION);
            $identity = $connection->selectOne('SELECT DATABASE() AS database_name, CURRENT_USER() AS account', [], false);
            $grants = $connection->select('SHOW GRANTS FOR CURRENT_USER()', [], false);
        } catch (Throwable) {
            throw new RuntimeException('Cannot connect to the demo MySQL database with the configured user.');
        }

        if ($identity?->database_name !== $demo['database']
            || explode('@', (string) $identity?->account, 2)[0] !== $demo['username']) {
            throw new RuntimeException('MySQL selected an unexpected database or account.');
        }

        $privileges = [];
        foreach ($grants as $row) {
            $grant = (string) array_values((array) $row)[0];
            if (stripos($grant, 'WITH GRANT OPTION') !== false) {
                throw new RuntimeException('The demo MySQL user must not have grant privileges.');
            }

            if (preg_match('/\AGRANT USAGE ON \*\.\* TO /i', $grant)) {
                continue;
            }

            if (! preg_match('/\AGRANT ([A-Z_, ]+) ON `([^`]+)`\.\* TO /i', $grant, $match)
                || str_replace('\\_', '_', $match[2]) !== $demo['database']) {
                throw new RuntimeException('Grant the demo MySQL user direct access to the demo schema only.');
            }

            $privileges = [...$privileges, ...array_map('trim', explode(',', strtoupper($match[1])))];
        }

        $required = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'INDEX', 'REFERENCES'];
        if (! in_array('ALL PRIVILEGES', $privileges, true) && array_diff($required, $privileges) !== []) {
            throw new RuntimeException('The demo schema grants are missing required migration or data permissions.');
        }
    }
}
