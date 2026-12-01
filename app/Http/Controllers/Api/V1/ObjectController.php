<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\V1\ResourceTypeRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ResourceRequest;
use App\Http\Resources\Api\V1\MetaDocument;
use App\Http\Resources\Api\V1\ObjectResource;
use App\Http\Resources\Api\V1\ResourceCollection;
use App\Models\BillRelatedModel;
use App\Models\DeviceRelatedModel;
use App\Models\PortRelatedModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ObjectController extends Controller
{
    public function __construct(private readonly ResourceTypeRegistry $resources)
    {
    }

    public function types(ResourceRequest $request): MetaDocument
    {
        $request->allowIncludes([]);
        foreach (['fields', 'filter', 'page', 'sort'] as $parameter) {
            if ($request->query->has($parameter)) {
                $this->badParameter($parameter, "Unsupported query parameter: $parameter");
            }
        }

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $types = [];
        if ($user->can('viewAny', \App\Models\Device::class)) {
            $types[] = [
                'type' => 'devices',
                'links' => ['self' => route('api.v1.devices.index')],
            ];
        }
        if ($user->can('viewAny', \App\Models\Port::class)) {
            $types[] = [
                'type' => 'ports',
                'links' => ['self' => route('api.v1.ports.index')],
            ];
        }

        foreach ($this->resources->all() as $type => $resource) {
            if ($user->can('viewAny', $resource['policy'])) {
                $types[] = [
                    'type' => $type,
                    'links' => ['self' => route('api.v1.objects.list', $type)],
                ];
            }
        }

        return new MetaDocument(['resources' => $types]);
    }

    public function index(ResourceRequest $request, string $type): ResourceCollection
    {
        $resource = $this->resources->forType($type);
        $this->authorize('viewAny', $resource['policy']);
        $request->allowIncludes($this->allowedIncludes($resource['model']));

        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $modelClass = $resource['model'];
        $query = $modelClass::query(); // @phpstan-ignore staticMethod.notFound (class-string<Model>)

        if ($resource['hasAccess']) {
            $query->hasAccess($user); // @phpstan-ignore method.notFound (model scope)
        }

        $this->applyIdFilterAndSort($request, $query);
        $this->eagerLoadParent($query, $modelClass);
        $paginator = $this->paginateVisible($request, $query, $resource);

        return ObjectResource::collection($paginator);
    }

    public function show(ResourceRequest $request, string $type, string $id): ObjectResource
    {
        $resource = $this->resources->forType($type);
        $request->allowIncludes($this->allowedIncludes($resource['model']));
        foreach (['filter', 'page', 'sort'] as $parameter) {
            if ($request->query->has($parameter)) {
                $this->badParameter($parameter, "Unsupported query parameter: $parameter");
            }
        }

        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $modelClass = $resource['model'];
        $query = $modelClass::query(); // @phpstan-ignore staticMethod.notFound (class-string<Model>)

        if ($resource['hasAccess']) {
            $query->hasAccess($user); // @phpstan-ignore method.notFound (model scope)
        }

        $this->eagerLoadParent($query, $modelClass);
        $model = $query->findOrFail($id);
        $this->authorizeResource($resource, $model);

        return new ObjectResource($model);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applyIdFilterAndSort(ResourceRequest $request, Builder $query): void
    {
        $filters = (array) $request->input('filter', []);
        foreach ($filters as $name => $operators) {
            if ($name !== 'id' || ! is_array($operators) || count($operators) !== 1) {
                $this->badParameter("filter[$name]", "Unsupported filter: $name");
            }

            $operator = array_key_first($operators);
            $value = $operators[$operator];
            $key = $query->getModel()->getQualifiedKeyName();

            if (in_array($operator, ['eq', 'neq'], true) && is_scalar($value)) {
                $query->where($key, $operator === 'eq' ? '=' : '!=', (string) $value);
                continue;
            }

            if (in_array($operator, ['in', 'not_in'], true)) {
                $values = is_array($value) ? $value : explode(',', (string) $value);
                if (count($values) > 100 || array_filter($values, fn ($item) => ! is_scalar($item))) {
                    $this->badParameter('filter[id]', 'The id set must contain at most 100 scalar values.');
                }

                $operator === 'in'
                    ? $query->whereIn($key, $values)
                    : $query->whereNotIn($key, $values);
                continue;
            }

            $this->badParameter('filter[id]', 'Only eq, neq, in, and not_in id filters are supported.');
        }

        $sort = $request->input('sort');
        if ($sort !== null) {
            if (! is_string($sort)) {
                $this->badParameter('sort', 'Sort must be a comma-separated string.');
            }

            $sortFields = array_values(array_filter(explode(',', $sort)));
            foreach ($sortFields as $sortField) {
                if ($sortField !== 'id') {
                    $this->badParameter('sort', "Unsupported sort: $sortField");
                }

                $query->orderBy($query->getModel()->getQualifiedKeyName());
            }

            if ($sortFields === []) {
                $query->orderBy($query->getModel()->getQualifiedKeyName());
            }
        }

        if ($sort === null) {
            $query->orderBy($query->getModel()->getQualifiedKeyName());
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @param  class-string<Model>  $modelClass
     * @param  array{model: class-string<Model>, policy: class-string<Model>, rowScoped: bool, hasAccess: bool}  $resource
     * @return LengthAwarePaginator<int, Model>
     */
    private function paginateVisible(ResourceRequest $request, Builder $query, array $resource): LengthAwarePaginator
    {
        $page = $request->integer('page.number', 1);
        $perPage = $request->integer('page.size', ResourceRequest::DEFAULT_PAGE_SIZE);

        if (! $resource['rowScoped']) {
            $this->authorize('view', $resource['policy']);

            return $query->paginate(perPage: $perPage, page: $page);
        }

        if ($resource['hasAccess']) {
            return $query->paginate(perPage: $perPage, page: $page);
        }

        // Some small user-owned resources have per-record policies but no SQL
        // hasAccess scope. Filter them before pagination so totals and page
        // contents do not disclose records the caller cannot view.
        $visible = [];
        $total = 0;
        $offset = ($page - 1) * $perPage;
        $gate = Gate::forUser($request->user());

        $query->chunkById(500, function (Collection $models) use (&$visible, &$total, $offset, $perPage, $gate): void {
            foreach ($models as $model) {
                if (! $gate->allows('view', $model)) {
                    continue;
                }

                if ($total >= $offset && count($visible) < $perPage) {
                    $visible[] = $model;
                }

                $total++;
            }
        }, $query->getModel()->getKeyName());

        return new LengthAwarePaginator(
            $visible,
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );
    }

    /**
     * @param  array{model: class-string<Model>, policy: class-string<Model>, rowScoped: bool, hasAccess: bool}  $resource
     */
    private function authorizeResource(array $resource, Model $model): void
    {
        if ($resource['policy'] === $resource['model']) {
            $this->authorize('view', $model);

            return;
        }

        $parent = match (true) {
            $model instanceof DeviceRelatedModel => $model->device,
            $model instanceof PortRelatedModel => $model->port,
            $model instanceof BillRelatedModel => $model->bill,
            default => null,
        };

        abort_if($parent === null, 404);
        $this->authorize('view', $parent);
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return list<string>
     */
    private function allowedIncludes(string $modelClass): array
    {
        if (is_subclass_of($modelClass, DeviceRelatedModel::class)) {
            return ['device'];
        }

        if (is_subclass_of($modelClass, PortRelatedModel::class)) {
            return ['port'];
        }

        if (is_subclass_of($modelClass, BillRelatedModel::class)) {
            return ['bill'];
        }

        return [];
    }

    /**
     * @param  Builder<Model>  $query
     * @param  class-string<Model>  $modelClass
     */
    private function eagerLoadParent(Builder $query, string $modelClass): void
    {
        if (is_subclass_of($modelClass, DeviceRelatedModel::class)) {
            $query->with('device');
        } elseif (is_subclass_of($modelClass, PortRelatedModel::class)) {
            $query->with('port.device');
        } elseif (is_subclass_of($modelClass, BillRelatedModel::class)) {
            $query->with('bill');
        }
    }

    private function badParameter(string $parameter, string $message): never
    {
        throw ValidationException::withMessages([$parameter => $message])->status(400);
    }
}
