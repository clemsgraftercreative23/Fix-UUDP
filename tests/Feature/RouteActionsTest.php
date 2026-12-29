<?php

namespace Tests\Feature;

use Tests\TestCase;

class RouteActionsTest extends TestCase
{
    /** Route ke method yang tidak ada menghasilkan error 500, bukan 404. */
    public function test_every_route_points_to_an_existing_method()
    {
        $missing = [];
        foreach ($this->app['router']->getRoutes() as $route) {
            $action = $route->getActionName();
            if (strpos($action, '@') === false) {
                continue;
            }
            list($class, $method) = explode('@', $action);
            if (!class_exists($class) || !method_exists($class, $method)) {
                $missing[] = implode('|', $route->methods()) . ' ' . $route->uri() . ' -> ' . $action;
            }
        }

        $this->assertSame([], $missing);
    }
}
