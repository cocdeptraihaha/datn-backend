<?php

namespace App\Console\Commands;

use Database\Seeders\FullDemoPlatformSeeder;
use Illuminate\Console\Command;
use Throwable;

class SeedFullDemo extends Command
{
    protected $signature = 'demo:seed
        {--database-directory= : Dedicated directory for isolated demo SQLite files (default: storage/app/demo-platform)}';

    protected $description = 'Provision an isolated local demo platform with the Bếp Nhà and Góc Số shops';

    public function handle(FullDemoPlatformSeeder $seeder): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Refusing to seed demo data outside local/testing (APP_ENV='.app()->environment().').');

            return self::FAILURE;
        }

        $connection = (string) config('database.default');
        $driver = (string) config("database.connections.{$connection}.driver");

        if ($driver !== 'sqlite') {
            $this->error("Refusing to seed demo data while the configured database driver is [{$driver}].");
            $this->line('This command only provisions dedicated local SQLite files. Run it with DB_CONNECTION=sqlite for this process.');

            return self::FAILURE;
        }

        $password = $this->resolvePassword();

        if ($password === null) {
            return self::FAILURE;
        }

        try {
            $stats = $seeder->seed((string) $this->option('database-directory'), $password);
        } catch (Throwable $exception) {
            $this->error('Demo seeding failed: '.$exception->getMessage());
            $this->line('Partial demo data is kept for a safe retry. Run the same command again to continue.');

            return self::FAILURE;
        }

        $this->info('Demo platform seeded.');
        $this->line('Central SQLite: '.$stats['central_database']);
        $this->line('Super Admin: '.$stats['super_admin_email']);

        foreach ($stats['tenants'] as $tenant) {
            $this->line(sprintf('Shop: %s -> http://%s (%s)', $tenant['id'], $tenant['domain'], $tenant['database']));
        }

        $this->line(sprintf(
            'Fixtures: %d users, %d plans, %d customer accounts, %d subscriptions, %d platform invoices.',
            $stats['users'],
            $stats['plans'],
            $stats['customer_accounts'],
            $stats['subscriptions'],
            $stats['platform_invoices'],
        ));

        foreach ($stats['tenant_scenarios'] as $profile => $result) {
            $this->line(sprintf('Tenant scenario [%s]: %s', $profile, json_encode($result, JSON_UNESCAPED_UNICODE)));
        }

        $this->line('The demo password came from DATN_DEMO_PASSWORD or the hidden prompt; it is not stored or printed.');

        return self::SUCCESS;
    }

    private function resolvePassword(): ?string
    {
        $password = env('DATN_DEMO_PASSWORD');

        if (! is_string($password) || $password === '') {
            if (! $this->input->isInteractive()) {
                $this->error('DATN_DEMO_PASSWORD is required when the command runs non-interactively.');

                return null;
            }

            $password = $this->secret('Demo password ('.FullDemoPlatformSeeder::MIN_PASSWORD_LENGTH.'-'.FullDemoPlatformSeeder::MAX_PASSWORD_LENGTH.' characters)');
        }

        if (! is_string($password)) {
            $this->error('A demo password is required.');

            return null;
        }

        $length = strlen($password);

        if ($length < FullDemoPlatformSeeder::MIN_PASSWORD_LENGTH || $length > FullDemoPlatformSeeder::MAX_PASSWORD_LENGTH) {
            $this->error(sprintf(
                'Demo password must be between %d and %d characters.',
                FullDemoPlatformSeeder::MIN_PASSWORD_LENGTH,
                FullDemoPlatformSeeder::MAX_PASSWORD_LENGTH,
            ));

            return null;
        }

        return $password;
    }
}
