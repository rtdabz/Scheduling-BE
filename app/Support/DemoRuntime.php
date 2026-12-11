<?php

namespace App\Support;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use RuntimeException;

final class DemoRuntime
{
    public const MOUNT = '/demo-api';

    private const READY_VERSION = 'anonymous-roster-v1';

    public static function mount(Request $request, Application $app): Request
    {
        if (! str_starts_with($request->getPathInfo(), self::MOUNT.'/api/')) {
            return $request;
        }

        self::boot($app, serveRequests: true);

        // Preserve the external URL for generated links, while routing within the usual /api tree.
        $script = $request->getBaseUrl().self::MOUNT.'/index.php';

        return $request->duplicate(server: array_replace($request->server->all(), [
            'SCRIPT_NAME' => $script,
            'PHP_SELF' => $script,
        ]));
    }

    public static function boot(Application $app, bool $serveRequests = false, bool $worker = false): void
    {
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($serveRequests, $worker): void {
            if ($serveRequests) {
                config(['app.debug' => false]);
            }
            if (! config('demo.enabled')) {
                self::unavailable($serveRequests, 404, 'Demo access is disabled.');

                return;
            }

            try {
                $connection = DemoDatabase::configuration();
                $appKey = config('app.key');
                if (! is_string($appKey) || $appKey === '') {
                    throw new RuntimeException('The application key must be configured.');
                }

                if ($serveRequests || $worker) {
                    $app->instance('demo.runtime.lease', self::lease(LOCK_SH));
                    if (! self::ready()) {
                        throw new RuntimeException('The demo schema has not been initialized.');
                    }
                }
            } catch (RuntimeException $e) {
                self::unavailable($serveRequests, 503, $e->getMessage());

                return;
            }

            $diskRoot = storage_path('app/demo');
            $database = DemoDatabase::CONNECTION;
            config([
                'demo.active' => true,
                'app.key' => 'base64:'.base64_encode(hash_hmac('sha256', 'wicars-demo-app-key', $appKey."\0".$connection['password'], true)),
                'app.previous_keys' => [],
                'app.debug' => false,
                'database.default' => $database,
                'database.connections' => [$database => $connection],
                'cache.default' => 'database',
                'cache.stores.database.connection' => $database,
                'cache.stores.database.lock_connection' => $database,
                'session.driver' => 'database',
                'session.connection' => $database,
                'session.cookie' => 'wicars_demo_session',
                'session.path' => self::MOUNT,
                'session.lifetime' => 60,
                'queue.default' => 'database',
                'queue.connections.database.connection' => $database,
                'queue.batching.database' => $database,
                'queue.failed.database' => $database,
                'queue.failed.driver' => 'database-uuids',
                'broadcasting.default' => 'null',
                'mail.default' => 'array',
                'services.google.client_id' => null,
                'services.google.client_secret' => null,
                'cors.supports_credentials' => false,
                'filesystems.default' => 'local',
                'filesystems.disks.local.root' => $diskRoot.'/private',
                'filesystems.disks.public.root' => $diskRoot.'/public',
                'filesystems.disks.public.url' => rtrim((string) config('app.url'), '/').self::MOUNT.'/storage',
            ]);
        });
    }

    public static function active(): bool
    {
        return config('demo.active', false) === true;
    }

    /** @return resource */
    public static function lease(int $operation)
    {
        $lock = @fopen(self::stateFile('demo-reset.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('The demo lock file is not writable.');
        }
        if (! flock($lock, $operation | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('The demo is busy. Try again after the active requests or worker have finished.');
        }

        return $lock;
    }

    public static function ready(): bool
    {
        return @file_get_contents(self::stateFile('demo-db.ready')) === self::readyFingerprint();
    }

    public static function ownsSchema(): bool
    {
        return @file_get_contents(self::stateFile('demo-db.owned')) === self::fingerprint();
    }

    public static function markSchemaOwned(): void
    {
        File::replace(self::stateFile('demo-db.owned'), self::fingerprint(), 0600);
    }

    public static function markReady(bool $ready): void
    {
        $path = self::stateFile('demo-db.ready');
        if ($ready) {
            File::replace($path, self::readyFingerprint(), 0600);
        } elseif (is_file($path) && ! unlink($path)) {
            throw new RuntimeException('Could not mark the demo offline before reset.');
        }
    }

    private static function fingerprint(): string
    {
        $connection = config('database.connections.demo');

        return hash('sha256', implode('|', [$connection['host'], $connection['port'], $connection['database'], $connection['username']]));
    }

    private static function readyFingerprint(): string
    {
        return self::READY_VERSION.':'.self::fingerprint();
    }

    private static function stateFile(string $name): string
    {
        return config('demo.state_directory').'/'.$name;
    }

    private static function unavailable(bool $serveRequests, int $status, string $reason): void
    {
        if (! $serveRequests) {
            throw new RuntimeException($reason);
        }

        // Complete Laravel bootstrap so the API can return a generic error with CORS headers.
        config([
            'demo.http_status' => $status,
            'database.default' => DemoDatabase::CONNECTION,
            'database.connections' => [],
            'cache.default' => 'array',
        ]);
    }
}
