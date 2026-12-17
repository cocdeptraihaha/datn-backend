<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\App;
use App\Services\Platform\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SuperAdminAppController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = App::query()
            ->select(['id', 'name', 'client_id', 'scopes', 'redirect_uri', 'is_active'])
            ->withCount('installations')
            ->orderByDesc('id');

        $search = trim((string) ($validated['search'] ?? ''));

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->whereLike('name', "%{$search}%")
                    ->orWhereLike('client_id', "%{$search}%")
                    ->orWhereLike('scopes', "%{$search}%");
            });
        }

        $apps = $query
            ->paginate((int) ($validated['per_page'] ?? 15), ['*'], 'page', $validated['page'] ?? 1)
            ->withQueryString()
            ->through(fn (App $app) => $this->row($app));

        return ApiResponse::paginated($apps);
    }

    public function show(App $app): JsonResponse
    {
        $app->loadCount('installations');

        return ApiResponse::item($this->row($app));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'client_id' => ['required', 'string', 'max:255', Rule::unique('apps', 'client_id')],
            'client_secret' => 'required|string|max:255',
            'scopes' => 'nullable|string|max:255',
            'redirect_uri' => 'required|string|max:255|url:http,https',
            'is_active' => 'sometimes|boolean',
        ]);

        $app = App::create([
            'name' => $validated['name'],
            'client_id' => $validated['client_id'],
            'client_secret' => $validated['client_secret'],
            'scopes' => $validated['scopes'] ?? null,
            'redirect_uri' => $validated['redirect_uri'],
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        $app->loadCount('installations');

        $this->audit->record($request->user(), 'app.created', 'app', $app->id, 'success', null, [
            'after' => $this->row($app),
        ]);

        return ApiResponse::entity($this->row($app), 'App created successfully.', [], 201);
    }

    public function update(Request $request, App $app): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'client_id' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('apps', 'client_id')->ignore($app->id)],
            'client_secret' => 'sometimes|nullable|string|max:255',
            'scopes' => 'sometimes|nullable|string|max:255',
            'redirect_uri' => 'sometimes|required|string|max:255|url:http,https',
            'is_active' => 'sometimes|boolean',
        ]);

        $before = $this->row($app->loadCount('installations'));
        $secretChanged = false;

        foreach (['name', 'client_id', 'scopes', 'redirect_uri'] as $field) {
            if (array_key_exists($field, $validated)) {
                $app->{$field} = $validated[$field];
            }
        }

        if (array_key_exists('is_active', $validated)) {
            $app->is_active = (bool) $validated['is_active'];
        }

        if (array_key_exists('client_secret', $validated) && filled($validated['client_secret'])) {
            $app->client_secret = $validated['client_secret'];
            $secretChanged = true;
        }

        $app->save();
        $app->loadCount('installations');

        $this->audit->record($request->user(), 'app.updated', 'app', $app->id, 'success', null, [
            'before' => $before,
            'after' => $this->row($app) + ['client_secret_changed' => $secretChanged],
        ]);

        return ApiResponse::entity($this->row($app), 'App updated successfully.');
    }

    public function destroy(Request $request, App $app): JsonResponse
    {
        $app->loadCount('installations');

        if ((int) $app->installations_count > 0) {
            return response()->json([
                'message' => 'Cannot delete app with existing installations.',
            ], 409);
        }

        $before = $this->row($app);
        $app->delete();

        $this->audit->record($request->user(), 'app.deleted', 'app', $app->id, 'success', null, [
            'before' => $before,
        ]);

        return response()->json([
            'message' => 'App deleted successfully.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(App $app): array
    {
        return [
            'id' => (int) $app->id,
            'name' => $app->name,
            'client_id' => $app->client_id,
            'scopes' => $app->scopes,
            'redirect_uri' => $app->redirect_uri,
            'is_active' => (bool) $app->is_active,
            'installations_count' => (int) ($app->installations_count ?? 0),
        ];
    }
}
