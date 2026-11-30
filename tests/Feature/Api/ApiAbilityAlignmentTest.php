<?php

namespace Tests\Feature\Api;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * TC-4 (#627, amendment A1): an API write must carry the same non-access permission its dashboard twin
 * needs, so the next gap of this kind fails CI instead of needing another audit. The twin is found by
 * route name (`api.x.y` → `x.y`), which is how the API routes mirror the web ones.
 */
class ApiAbilityAlignmentTest extends TestCase
{
    /** API route name => why it may lack its twin's narrower permission. Every entry needs a reason. */
    private const ALLOWED = [
        // none today; add with a reason when a deliberate difference appears
    ];

    public function test_every_api_write_matches_its_dashboard_twin(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes());
        $byname = $routes->filter(fn (RoutingRoute $route) => $route->getName() !== null)
            ->keyBy(fn (RoutingRoute $route) => $route->getName());

        $gaps = [];
        foreach ($routes as $api) {
            $name = $api->getName();
            if ($name === null || ! str_starts_with($api->uri(), 'api/v1/')) {
                continue;
            }
            if (array_intersect($api->methods(), ['POST', 'PATCH', 'PUT', 'DELETE']) === []) {
                continue;
            }
            if (array_key_exists($name, self::ALLOWED)) {
                continue;
            }

            $twin = $byname->get(preg_replace('/^api\./', '', $name));
            if (! $twin) {
                continue; // no dashboard twin: not this rule's subject
            }

            $required = array_values(array_filter(
                $this->middlewareParams($twin, 'PermissionMiddleware'),
                fn (string $permission) => ! str_ends_with($permission, '-access'),
            ));
            if ($required === []) {
                continue; // the twin asks no narrower right than access
            }

            $abilities = $this->middlewareParams($api, 'CheckAbilities');
            $missing = array_values(array_diff($required, $abilities));
            if ($missing !== []) {
                $gaps[] = $name.' needs abilities:'.implode(',', $missing);
            }
        }

        $this->assertSame([], $gaps, "API writes without their dashboard twin's permission:\n".implode("\n", $gaps));
    }

    public function test_every_allowlist_entry_carries_a_reason(): void
    {
        foreach (self::ALLOWED as $route => $reason) {
            $this->assertNotSame('', trim($reason), $route.' needs a reason in the allowlist');
        }
    }

    /**
     * The params of middleware whose class name ends with $class (aliases resolve to class names in
     * gatherMiddleware): `CheckAbilities:a,b` or `PermissionMiddleware:a`.
     *
     * @return list<string>
     */
    private function middlewareParams(RoutingRoute $route, string $class): array
    {
        $params = [];
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware) || ! str_contains($middleware, $class.':')) {
                continue;
            }
            $list = explode($class.':', $middleware, 2)[1];
            $params = array_merge($params, array_map('trim', explode(',', $list)));
        }

        return array_values(array_filter($params));
    }
}
