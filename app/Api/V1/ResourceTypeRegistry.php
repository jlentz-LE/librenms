<?php

namespace App\Api\V1;

use App\Models\Bill;
use App\Models\BillRelatedModel;
use App\Models\Device;
use App\Models\DeviceRelatedModel;
use App\Models\Port;
use App\Models\PortRelatedModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;
use ReflectionClass;
use ReflectionMethod;

/**
 * The read-only v1 resource types backed by models with Laravel view policies.
 *
 * Models without an explicit policy are only included when their access is
 * inherited from a device, port, or bill policy and the model has that
 * parent's hasAccess query scope.
 */
class ResourceTypeRegistry
{
    /**
     * @var array<string, array{
     *     model: class-string<Model>,
     *     policy: class-string<Model>,
     *     rowScoped: bool,
     *     hasAccess: bool
     * }>|null
     */
    private static ?array $resources = null;

    /**
     * @return array<string, array{
     *     model: class-string<Model>,
     *     policy: class-string<Model>,
     *     rowScoped: bool,
     *     hasAccess: bool
     * }>
     */
    public function all(): array
    {
        return self::$resources ??= $this->discover();
    }

    /**
     * @return array{
     *     model: class-string<Model>,
     *     policy: class-string<Model>,
     *     rowScoped: bool,
     *     hasAccess: bool
     * }
     */
    public function forType(string $type): array
    {
        return $this->all()[$type] ?? abort(404);
    }

    /**
     * @param  class-string<Model>  $model
     */
    public function typeFor(string $model): ?string
    {
        foreach ($this->all() as $type => $resource) {
            if ($resource['model'] === $model) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @return array<string, array{
     *     model: class-string<Model>,
     *     policy: class-string<Model>,
     *     rowScoped: bool,
     *     hasAccess: bool
     * }>
     */
    private function discover(): array
    {
        $resources = [];

        foreach (File::allFiles(app_path('Models')) as $file) {
            $relative = str_replace(DIRECTORY_SEPARATOR, '\\', $file->getRelativePathname());
            $class = 'App\\Models\\' . substr($relative, 0, -4);

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if (! $reflection->isInstantiable() || ! $reflection->isSubclassOf(Model::class)) {
                continue;
            }

            // These resources have dedicated endpoints and resource schemas.
            if (in_array($class, [Device::class, Port::class], true)) {
                continue;
            }

            [$policyModel, $hasExplicitPolicy] = $this->policyModel($class);
            if ($policyModel === null) {
                continue;
            }

            $policy = Gate::getPolicyFor($policyModel);
            if ($policy === null || ! method_exists($policy, 'viewAny') || ! method_exists($policy, 'view')) {
                continue;
            }

            $type = Str::kebab(Str::pluralStudly(class_basename($class)));
            if (isset($resources[$type])) {
                throw new LogicException("Duplicate v1 API resource type: $type");
            }

            $model = new $class;
            $view = new ReflectionMethod($policy, 'view');
            $resources[$type] = [
                'model' => $class,
                'policy' => $policyModel,
                'rowScoped' => $hasExplicitPolicy && $view->getNumberOfParameters() > 1,
                'hasAccess' => method_exists($model, 'scopeHasAccess'),
            ];
        }

        ksort($resources);

        return $resources;
    }

    /**
     * @param  class-string<Model>  $class
     * @return array{0: class-string<Model>|null, 1: bool}
     */
    private function policyModel(string $class): array
    {
        if (Gate::getPolicyFor($class) !== null) {
            return [$class, true];
        }

        if (is_subclass_of($class, DeviceRelatedModel::class)) {
            return [Device::class, false];
        }

        if (is_subclass_of($class, PortRelatedModel::class)) {
            return [Port::class, false];
        }

        if (is_subclass_of($class, BillRelatedModel::class)) {
            return [Bill::class, false];
        }

        return [null, false];
    }
}
