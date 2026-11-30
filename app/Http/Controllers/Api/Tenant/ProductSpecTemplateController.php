<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\ProductSpecTemplate;
use App\Models\UserTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductSpecTemplateController extends Controller
{
    private const TABLE = 'product_spec_templates';

    public function index(): JsonResponse
    {
        if (! Schema::hasTable(self::TABLE)) {
            return ApiResponse::collection([], ['available' => false]);
        }

        $templates = ProductSpecTemplate::query()
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (ProductSpecTemplate $template): array => $this->payload($template));

        return ApiResponse::collection($templates);
    }

    public function store(Request $request): JsonResponse
    {
        $membership = $request->attributes->get('tenant_membership');

        abort_unless($membership instanceof UserTenant, 403);

        $permissions = collect($membership->effectivePermissions());

        abort_unless(
            $permissions->contains('*')
                || $permissions->contains('products.create')
                || $permissions->contains('products.update'),
            403,
        );

        if (! Schema::hasTable(self::TABLE)) {
            return response()->json([
                'message' => 'Mẫu thông số chưa được bật cho cửa hàng này.',
            ], 503);
        }

        $validated = $this->validatedPayload($request);
        $nameKey = Str::lower($validated['name']);

        if (ProductSpecTemplate::query()->where('name_key', $nameKey)->exists()) {
            throw ValidationException::withMessages([
                'name' => 'Tên mẫu này đã tồn tại.',
            ]);
        }

        try {
            $template = ProductSpecTemplate::query()->create([
                'name' => $validated['name'],
                'name_key' => $nameKey,
                'fields' => $validated['fields'],
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'Tên mẫu này đã tồn tại.',
            ]);
        }

        return ApiResponse::item($this->payload($template), 201);
    }

    /**
     * Cập nhật mẫu thông số sản phẩm.
     */
    public function update(Request $request, string $template): JsonResponse
    {
        $id = filter_var($template, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        abort_if($id === false, 404);

        abort_unless(Schema::hasTable(self::TABLE), 503, 'Bảng mẫu thông số sản phẩm chưa được khởi tạo.');

        $existing = ProductSpecTemplate::query()->find($id, ['id', 'name', 'fields']);

        abort_if($existing === null, 404);

        $validated = $this->validatedPayload($request);
        $nameKey = Str::lower($validated['name']);

        if (ProductSpecTemplate::query()->whereKeyNot($id)->where('name_key', $nameKey)->exists()) {
            throw ValidationException::withMessages([
                'name' => 'Tên mẫu này đã tồn tại.',
            ]);
        }

        try {
            $existing->fill([
                'name' => $validated['name'],
                'name_key' => $nameKey,
                'fields' => $validated['fields'],
            ])->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'Tên mẫu này đã tồn tại.',
            ]);
        }

        $updated = ProductSpecTemplate::query()->find($id, ['id', 'name', 'fields']);

        abort_if($updated === null, 404);

        return ApiResponse::item($this->payload($updated), 200);
    }

    /**
     * Xóa mẫu thông số sản phẩm.
     */
    public function destroy(string $template): Response
    {
        $id = filter_var($template, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        abort_if($id === false, 404);

        abort_unless(Schema::hasTable(self::TABLE), 503, 'Bảng mẫu thông số sản phẩm chưa được khởi tạo.');

        $deleted = ProductSpecTemplate::query()->whereKey($id)->delete();

        abort_if($deleted === 0, 404);

        return response()->noContent();
    }

    /**
     * @return array{name: string, fields: array<int, string>}
     */
    private function validatedPayload(Request $request): array
    {
        $name = $request->input('name');
        $name = is_string($name) ? trim($name) : $name;

        $fields = $request->input('fields');

        if (is_array($fields)) {
            $fields = array_map(
                static fn ($field) => is_string($field) ? trim($field) : $field,
                $fields,
            );
        }

        /** @var array{name: string, fields: array<int, string>} $validated */
        $validated = Validator::make(
            [
                'name' => $name,
                'fields' => $fields,
            ],
            [
                'name' => ['required', 'string', 'min:1', 'max:100'],
                'fields' => ['required', 'array', 'list', 'min:1', 'max:50'],
                'fields.*' => ['required', 'string', 'max:160', 'distinct:ignore_case'],
            ],
        )->validate();

        return $validated;
    }

    /**
     * @return array{id: int, name: string, fields: array<int, string>}
     */
    private function payload(ProductSpecTemplate $template): array
    {
        return [
            'id' => $template->getKey(),
            'name' => $template->name,
            'fields' => $template->fields ?? [],
        ];
    }
}
