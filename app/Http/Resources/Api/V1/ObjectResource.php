<?php

namespace App\Http\Resources\Api\V1;

use App\Api\V1\ResourceTypeRegistry;
use App\Models\BillRelatedModel;
use App\Models\DeviceRelatedModel;
use App\Models\PortRelatedModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Read-only JSON:API resource for policy-backed model types without a dedicated resource yet.
 *
 * Model-hidden fields are honored, key columns are not serialized as attributes,
 * parent relationships are included only when permitted, and credential-like
 * fields are never serialized.
 *
 * @mixin Model
 */
class ObjectResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return app(ResourceTypeRegistry::class)->typeFor($this->model()::class) ?? abort(404);
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(Request $request): array
    {
        $attributes = $this->model()->attributesToArray();
        $primaryKey = $this->model()->getKeyName();

        foreach ($attributes as $name => $value) {
            $normalized = strtolower((string) $name);

            if ($name === $primaryKey || preg_match('/(?:^|_)(?:id|uuid)$/i', $normalized)) {
                unset($attributes[$name]);
                continue;
            }

            if (
                $normalized === 'data'
                || str_contains($normalized, 'config')
                || preg_match('/password|passwd|secret|token|credential|community|auth|private.?key|priv.?key|api.?key/i', $normalized)
            ) {
                unset($attributes[$name]);
            }
        }

        $result = [];
        foreach ($attributes as $name => $value) {
            $apiName = Str::camel((string) $name);
            if (! in_array($apiName, ['id', 'type', 'data', 'attributes', 'relationships', 'links', 'meta', 'included', 'errors', 'jsonapi'], true)) {
                $result[$apiName] = $value;
            }
        }

        return $result;
    }

    /**
     * @return array<string, class-string<JsonApiResource>>
     */
    public function toRelationships(Request $request): array
    {
        $relationship = $this->authorizedParent($request);

        return $relationship === null ? [] : [$relationship['name'] => $relationship['resource']];
    }

    /**
     * @return array<string, string>
     */
    protected function toRelationshipLinks(Request $request): array
    {
        $relationship = $this->authorizedParent($request);

        return $relationship === null ? [] : [$relationship['name'] => $relationship['url']];
    }

    /**
     * @return array<string, string>
     */
    public function toLinks(Request $request): array
    {
        return [
            'self' => route('api.v1.objects.show', [
                'type' => $this->toType($request),
                'id' => $this->model()->getKey(),
            ]),
        ];
    }

    private function model(): Model
    {
        /** @var Model $model */
        $model = $this->resource;

        return $model;
    }

    /**
     * Only publish a parent link or relationship identifier when the caller
     * can view the related object through its own policy.
     *
     * @return array{name: string, resource: class-string<JsonApiResource>, url: string}|null
     */
    private function authorizedParent(Request $request): ?array
    {
        $model = $this->model();
        $user = $request->user();

        if ($model instanceof DeviceRelatedModel) {
            $parent = $model->device;
            if ($parent && $user?->can('view', $parent)) {
                return [
                    'name' => 'device',
                    'resource' => DeviceResource::class,
                    'url' => route('api.v1.devices.show', $parent->device_id),
                ];
            }
        } elseif ($model instanceof PortRelatedModel) {
            $parent = $model->port;
            if ($parent && $user?->can('view', $parent)) {
                return [
                    'name' => 'port',
                    'resource' => PortResource::class,
                    'url' => route('api.v1.ports.show', $parent->port_id),
                ];
            }
        } elseif ($model instanceof BillRelatedModel) {
            $parent = $model->bill;
            if ($parent && $user?->can('view', $parent)) {
                $type = app(ResourceTypeRegistry::class)->typeFor(\App\Models\Bill::class);
                if ($type === null) {
                    return null;
                }

                return [
                    'name' => 'bill',
                    'resource' => self::class,
                    'url' => route('api.v1.objects.show', ['type' => $type, 'id' => $parent->bill_id]),
                ];
            }
        }

        return null;
    }
}
