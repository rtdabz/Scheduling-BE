<?php

namespace App\Console\Commands;

use App\Support\DemoDatabase;
use App\Support\DemoRuntime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class ResetDemoDatabase extends Command
{
    protected $signature = 'demo:reset
        {--check : Verify the demo database and grants without changing data}
        {--force : Confirm resetting an existing schema already initialized by this command}';

    protected $description = 'Initialize or rebuild only the dedicated MySQL demo database';

    public function handle(): int
    {
        try {
            DemoDatabase::verify();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('check')) {
            $this->info('The dedicated demo schema, MySQL account, and schema-only grants are verified.');

            return self::SUCCESS;
        }

        if (DemoRuntime::active()) {
            return $this->resetIsolatedSchema();
        }

        // Only this parent process can read production, and only to export roster display fields.
        if ($this->call('demo:sync-roster', ['--export' => true]) !== self::SUCCESS) {
            return self::FAILURE;
        }

        $arguments = [PHP_BINARY, base_path('artisan'), 'demo:reset'];
        if ($this->option('force')) {
            $arguments[] = '--force';
        }

        $process = new Process($arguments, base_path(), ['WICARS_DEMO_RUNTIME' => '1']);
        $process->setTimeout(600);

        return $process->run(fn ($type, $buffer) => $this->output->write($buffer));
    }

    private function resetIsolatedSchema(): int
    {
        if (DB::getDefaultConnection() !== DemoDatabase::CONNECTION) {
            $this->error('The isolated demo connection is not active.');

            return self::FAILURE;
        }

        try {
            $lock = DemoRuntime::lease(LOCK_EX);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        try {
            $builder = DB::connection(DemoDatabase::CONNECTION)->getSchemaBuilder();
            $schema = config('database.connections.demo.database');
            $populated = $builder->getTables($schema) !== [] || $builder->getViews($schema) !== [];
            if ($populated && ! DemoRuntime::ownsSchema()) {
                $this->error('This schema is populated and was not initialized by demo:reset. Use an empty demo schema.');

                return self::FAILURE;
            }
            if ($populated && ! $this->option('force')) {
                $this->error('This demo already contains records. Use --force only when you intend to erase the demo data.');

                return self::FAILURE;
            }

            DemoRuntime::markReady(false);
            DemoRuntime::markSchemaOwned();

            $migration = $this->callSilently($populated ? 'migrate:fresh' : 'migrate', [
                '--database' => DemoDatabase::CONNECTION,
                '--force' => true,
            ]);

            if ($migration !== self::SUCCESS || $this->callSilently('demo:provision') !== self::SUCCESS
                || $this->call('demo:sync-roster') !== self::SUCCESS) {
                $this->error('Demo initialization failed. The demo remains offline until initialization succeeds.');

                return self::FAILURE;
            }

            DemoRuntime::markReady(true);
        } catch (Throwable $e) {
            // Keep credentials, SQL, and generated demo passwords out of command output.
            $this->error('Demo initialization failed ('.class_basename($e).'). Check the isolated demo database and try again.');

            return self::FAILURE;
        } finally {
            fclose($lock);
        }

        $this->info('The demo schema is initialized and ready.');

        return self::SUCCESS;
    }
}
