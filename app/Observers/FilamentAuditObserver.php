<?php

namespace App\Observers;

use App\Models\User;
use App\Services\Platform\AuditLogger;
use App\Services\Platform\PlatformPermissionService;
use Illuminate\Database\Eloquent\Model;

/**
 * Filament writes go through Eloquent directly, not the platform controllers.
 * This observer gives those writes the same append-only audit trail.
 */
class FilamentAuditObserver
{
    public function created(Model $model): void
    {
        $this->log($model, 'created', ['after' => $this->safeAttributes($model)]);
    }

    public function updated(Model $model): void
    {
        $changes = $model->getChanges();
        unset($changes['updated_at']);

        $this->log($model, 'updated', [
            'before' => array_intersect_key($model->getOriginal(), $changes),
            'after' => $changes,
        ]);
    }

    public function deleted(Model $model): void
    {
        $this->log($model, 'deleted', ['before' => $this->safeAttributes($model)]);
    }

    private function log(Model $model, string $event, array $changes): void
    {
        if (! app()->bound('request')) {
            return;
        }

        $path = trim(request()->path(), '/');

        // Only Filament panel mutations; API controllers record their own audit entries.
        if (! str_starts_with($path, 'superadmin')) {
            return;
        }

        $actor = auth()->user();

        if (! $actor instanceof User || ! app(PlatformPermissionService::class)->isPlatformUser($actor)) {
            return;
        }

        app(AuditLogger::class)->record(
            $actor,
            'filament.'.strtolower(class_basename($model)).'.'.$event,
            class_basename($model),
            $model->getKey(),
            'success',
            null,
            $changes,
        );
    }

    private function safeAttributes(Model $model): array
    {
        $attributes = $model->attributesToArray();
        unset($attributes['password'], $attributes['remember_token']);

        return app(AuditLogger::class)->redact($attributes);
    }
}
