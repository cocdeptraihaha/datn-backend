<?php

namespace Tests\Feature\Contract;

use App\Models\Invoice;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class InvoiceSchemaPlacementTest extends TestCase
{
    public function test_invoice_model_uses_the_tenant_connection(): void
    {
        $declaringClass = (new \ReflectionMethod(Invoice::class, 'getConnectionName'))->getDeclaringClass()->getName();

        $this->assertNotSame(
            Invoice::class,
            $declaringClass,
            'Invoice không được pin connection central — nó là model tenant.',
        );
    }

    public function test_a_tenant_migration_creates_the_invoices_table(): void
    {
        $tenantMigrations = database_path('migrations/tenant');

        $createsInvoices = false;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tenantMigrations)) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            if (str_contains((string) file_get_contents($file->getPathname()), "create('invoices'")) {
                $createsInvoices = true;
                break;
            }
        }

        $this->assertTrue(
            $createsInvoices,
            'Thiếu migration tenant tạo bảng invoices — endpoint /api/admin/invoices sẽ 500 trên schema-per-tenant.',
        );
    }
}
