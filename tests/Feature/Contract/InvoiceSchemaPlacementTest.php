<?php

namespace Tests\Feature\Contract;

use App\Models\Invoice;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Concerns\AssertsJsonShape;
use Tests\TenantApiTestCase;

/**
 * Hồi quy cho lỗi "bảng invoices chỉ tồn tại ở schema public".
 *
 * Test suite chạy trên một database SQLite phẳng, nên cả migration central lẫn
 * tenant đều tạo bảng trong cùng file — đó là lý do lỗi này lọt qua toàn bộ
 * test trước đây. Hai test dưới đây khoá đúng thứ đã sai:
 *  1. Model Invoice là model tenant (không pin connection central).
 *  2. Có migration trong database/migrations/tenant tạo bảng.
 */
class InvoiceSchemaPlacementTest extends TenantApiTestCase
{
    use AssertsJsonShape;

    public function test_invoice_model_uses_the_tenant_connection(): void
    {
        // Model central phải tự khai báo getConnectionName(); model tenant thì
        // không. Nếu ai đó thêm method này vào Invoice, endpoint tenant sẽ đọc
        // nhầm schema central.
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

    public function test_the_invoices_table_is_available_inside_a_tenant_context(): void
    {
        $this->actingAsTenantRole('owner');

        $this->assertTrue(Schema::hasTable('invoices'));
    }
}
