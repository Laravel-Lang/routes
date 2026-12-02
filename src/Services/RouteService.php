<?php

declare(strict_types=1);

namespace LaravelLang\Routes\Services;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteUri;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Route as BaseRoute;
use Illuminate\Support\Facades\URL;
use LaravelLang\Config\Services\RouteLangConfig;
use LaravelLang\Locales\Facades\Locales;
use WeakMap;

use function end;
use function is_array;
use function is_string;
use function preg_match;
use function preg_quote;
use function rawurldecode;
use function rtrim;
use function strlen;
use function substr;
use function trim;

class RouteService
{
    public const string ParentNameAttribute      = 'laravelLangParentRouteName';
    public const string LocalizedPrefixAttribute = 'laravelLangLocalizedRoutePrefix';
    private const string ReservedSlugAttribute   = 'laravelLangReservedSlug';

    public function __construct(
        protected RouteLangConfig $routeConfig,
    ) {}

    public function group(Closure $callback): void
    {
        $groups = BaseRoute::getGroupStack();
        $parent = end($groups);

        BaseRoute::group([
            self::ParentNameAttribute => is_array($parent) ? ($parent['as'] ?? '') : '',
        ], function () use ($callback): void {
            $this->defaultGroup($callback);
            $this->prefixedGroup($callback);
        });
    }

    protected function defaultGroup(Closure $callback): void
    {
        $routes   = BaseRoute::getRoutes();
        $existing = new WeakMap;

        foreach ($routes->getRoutes() as $route) {
            $existing[$route] = true;
        }

        $parent = RouteUri::parse(trim(BaseRoute::getLastGroupPrefix(), '/'))->uri;
        $offset = $parent === '' ? 0 : strlen($parent) + 1;

        BaseRoute::middleware(
            $this->routeConfig->middlewares->default
        )->group($callback);

        $reserved = null;

        foreach ($routes->getRoutes() as $route) {
            if (isset($existing[$route]) || ! preg_match('/^\{(\w+)\??\}/', substr($route->uri(), $offset), $matches)) {
                continue;
            }

            $reserved ??= Locales::available(false)
                ->merge(Locales::available())
                ->uniqueStrict()
                ->map(static fn (string $locale): string => preg_quote($locale))
                ->implode('|');

            $this->reserveSlug($route, $matches[1], $reserved);
        }
    }

    protected function reserveSlug(Route $route, string $parameter, string $reserved): void
    {
        // Keep the original requirement, including Symfony's default separator rules.
        foreach ($route->toSymfonyRoute()->compile()->getTokens() as $token) {
            if (! is_array($token) || ($token[3] ?? null) !== $parameter || ! is_string($token[2] ?? null)) {
                continue;
            }

            $route->where($parameter, '(?!(?:' . $reserved . ')(?:/|\z))(?:' . $token[2] . ')');
            $route->action[self::ReservedSlugAttribute] = true;

            return;
        }
    }

    /** @param array<array-key, mixed> $parameters */
    public static function canUseUnprefixedRoute(string $name, array $parameters): bool
    {
        $routes = BaseRoute::getRoutes();
        $route  = $routes->getByName($name);

        if (! $route?->getAction(self::ReservedSlugAttribute)) {
            return true;
        }

        // Match the route path before the application's URL formatting is applied.
        $generator = new UrlGenerator($routes, Request::create('/'));
        $generator->defaults(URL::getDefaultParameters());

        $url  = $generator->toRoute($route, $parameters, false);
        $path = rtrim(Request::create($url)->getPathInfo(), '/') ?: '/';

        return preg_match($route->toSymfonyRoute()->compile()->getRegex(), rawurldecode($path)) === 1;
    }

    protected function prefixedGroup(Closure $callback): void
    {
        $prefix = $this->routeConfig->routeNamePrefix();

        BaseRoute::group([
            'prefix'                       => '{' . $this->routeConfig->name->parameter . '}',
            'as'                           => $prefix,
            'middleware'                   => $this->routeConfig->middlewares->prefix,
            self::LocalizedPrefixAttribute => $prefix,
        ], $callback);
    }
}
