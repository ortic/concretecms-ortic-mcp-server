<?php

namespace Ortic\McpServer\Mcp\Tools;

use Concrete\Core\Api\ApiRouteList;
use Concrete\Core\Api\OpenApi\SpecGenerator;
use Concrete\Core\Application\Application;
use Concrete\Core\Http\Request;
use Concrete\Core\Routing\Route;
use Concrete\Core\Routing\RouteActionFactoryInterface;
use Concrete\Core\Routing\Router;
use League\Fractal\Manager;
use League\Fractal\Resource\ResourceInterface;
use League\Fractal\Scope;
use League\Fractal\Serializer\DataArraySerializer;
use Ortic\McpServer\Mcp\Args;
use Ortic\McpServer\Mcp\Tool;
use Ortic\McpServer\Mcp\ToolContext;
use Ortic\McpServer\Mcp\ToolError;
use Ortic\McpServer\Mcp\ToolProviderInterface;
use Ortic\McpServer\Settings;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

/**
 * Tools generated from the REST API of Concrete CMS (experimental): one tool for every operation
 * that is described in the OpenAPI specification of the site and has an API route, including the
 * operations added by packages and the Express objects included in the REST API.
 *
 * A call is dispatched to the controller of the route inside this PHP process, as the user of the
 * token. The REST API does not have to be enabled, and its OAuth middleware is not involved: the
 * scope of the route is checked here, against the scopes allowed in the settings.
 */
class RestApiTools implements ToolProviderInterface
{
    public const GROUP = 'rest_api';

    private const API_PREFIX = 'ccm/api/';
    private const CACHE_KEY = 'ortic_mcp_server/rest_api_operations';
    private const CACHE_TTL = 300;
    private const MAX_SCHEMA_DEPTH = 8;

    /** @var array<string, Route>|null */
    private ?array $routes = null;

    public function __construct(private Application $app, private Settings $settings)
    {
    }

    public function getTools(): array
    {
        if (!$this->settings->isRestApiEnabled()) {
            return [];
        }
        $routes = $this->getRoutes();
        $tools = [];
        foreach ($this->getOperations() as $operation) {
            $route = $routes[$operation['key']] ?? null;
            if ($route === null) {
                continue;
            }
            $scopes = self::routeScopes($route);
            if (!$this->settings->isRestApiScopeAllowed($scopes)) {
                continue;
            }
            $description = $operation['description'] . sprintf(' (REST API: %s /%s', $operation['method'], $operation['path']);
            $description .= $scopes === [] ? ')' : sprintf(', scope %s)', implode(' or ', $scopes));
            $tools[] = new Tool(
                name: $operation['name'],
                group: self::GROUP,
                title: $operation['title'],
                description: $description,
                properties: $operation['properties'],
                required: $operation['required'],
                readOnly: $operation['method'] === 'GET',
                destructive: $operation['method'] === 'DELETE',
                handler: fn (Args $args, ToolContext $ctx) => $this->call($operation, $route, $args),
                idempotent: in_array($operation['method'], ['GET', 'PUT', 'DELETE'], true)
            );
        }

        return $tools;
    }

    /**
     * The scopes of all the operations that could become tools, for the settings page.
     *
     * @return string[]
     */
    public function getKnownScopes(): array
    {
        $routes = $this->getRoutes();
        $scopes = [];
        foreach ($this->getOperations() as $operation) {
            if (isset($routes[$operation['key']])) {
                $scopes = array_merge($scopes, self::routeScopes($routes[$operation['key']]));
            }
        }
        $scopes = array_values(array_unique($scopes));
        sort($scopes);

        return $scopes;
    }

    private function call(array $operation, Route $route, Args $args)
    {
        $values = $args->all();
        $path = $operation['path'];
        foreach ($operation['path_params'] as $name) {
            $value = $values[$name] ?? null;
            if (!is_scalar($value) || (string) $value === '') {
                throw new ToolError(sprintf('Missing required argument "%s".', $name));
            }
            $path = str_replace('{' . $name . '}', rawurlencode((string) $value), $path);
        }
        $query = [];
        foreach ($operation['query_params'] as $name => $joinArrays) {
            if (!isset($values[$name])) {
                continue;
            }
            $value = $values[$name];
            if (is_bool($value)) {
                $value = $value ? '1' : '0';
            } elseif (is_array($value) && $joinArrays && array_is_list($value)) {
                $value = implode(',', $value);
            }
            $query[$name] = $value;
        }
        $body = null;
        if ($operation['body'] !== null) {
            $body = $args->object('body', null, $operation['body_required']);
        }

        $current = Request::getInstance();
        $server = [];
        foreach (['HTTP_HOST', 'SERVER_NAME', 'SERVER_PORT', 'HTTPS', 'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_FORWARDED_PORT', 'HTTP_USER_AGENT'] as $key) {
            if ($current->server->has($key)) {
                $server[$key] = $current->server->get($key);
            }
        }
        $server['HTTP_ACCEPT'] = 'application/json';
        $method = $operation['method'];
        // Concrete adds a trailing slash to the paths of its routes: follow the route.
        $uri = '/' . $path . (str_ends_with($route->getPath(), '/') ? '/' : '');
        if ($method === 'GET' || $body === null) {
            $request = Request::create($uri, $method, $query, [], [], $server);
        } elseif ($operation['body'] === 'form') {
            $request = Request::create($uri, $method, $body, [], [], $server);
            $request->query->replace($query);
        } else {
            $server['CONTENT_TYPE'] = 'application/json';
            $request = Request::create($uri, $method, [], [], [], $server, (string) json_encode($body === [] ? new \stdClass() : $body));
            $request->query->replace($query);
        }
        if ($current->hasCustomRequestUser()) {
            $request->setCustomRequestUser($current->getCustomRequestUser());
        }

        $collection = new RouteCollection();
        $collection->add('operation', $route);
        try {
            $attributes = (new UrlMatcher($collection, (new RequestContext())->fromRequest($request)))->match($uri);
        } catch (\Symfony\Component\Routing\Exception\ExceptionInterface $e) {
            throw new ToolError(sprintf('The arguments do not match the path of this operation: /%s (%s)', $operation['path'], $e->getMessage() ?: (new \ReflectionClass($e))->getShortName()));
        }
        unset($attributes['_route']);
        $request->attributes->add($attributes);
        $request->attributes->set('_route', $route);
        $request->attributes->set('oauth_scopes', self::routeScopes($route));

        // The controllers of the API read the request from the container.
        $hadBinding = $this->app->bound(Request::class);
        Request::setInstance($request);
        $this->app->instance(Request::class, $request);
        try {
            $response = $this->app->make(Router::class)->resolveAction($route)->execute($request, $route, $attributes);
            if ($response instanceof ResourceInterface) {
                $fractal = new Manager();
                $fractal->setSerializer(new DataArraySerializer());
                $includes = $query['includes'] ?? ($query['include'] ?? null);
                if (is_string($includes) && $includes !== '') {
                    $fractal->parseIncludes($includes);
                }
                $response = $fractal->createData($response);
            }
            if ($response instanceof Scope) {
                return $response->toArray();
            }
        } finally {
            Request::setInstance($current);
            if ($hadBinding) {
                $this->app->instance(Request::class, $current);
            } else {
                $this->app->forgetInstance(Request::class);
            }
        }

        if (!$response instanceof Response) {
            return $response;
        }
        $content = (string) $response->getContent();
        $decoded = json_decode($content, true);
        $status = $response->getStatusCode();
        if ($status >= 400) {
            $message = $content;
            if (is_array($decoded)) {
                $errors = $decoded['errors'] ?? ($decoded['error'] ?? null);
                $message = is_array($errors) ? implode(' ', array_filter($errors, 'is_string')) : (is_string($errors) ? $errors : $content);
            }
            throw new ToolError(sprintf('HTTP %d: %s', $status, $message !== '' ? $message : 'The operation failed.'));
        }
        if ($content === '') {
            return ['status' => $status];
        }

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $content;
    }

    /**
     * The API routes by "METHOD path" (with anonymous placeholders): the ones registered on the site
     * (by the core when the REST API is enabled, and by packages), and the ones of the core when it is not.
     *
     * @return array<string, Route>
     */
    private function getRoutes(): array
    {
        if ($this->routes !== null) {
            return $this->routes;
        }
        $router = $this->app->make(Router::class);
        $collections = [$router->getRoutes()];
        if (!$this->app->make('config')->get('concrete.api.enabled') && class_exists(ApiRouteList::class)) {
            $private = new Router(new RouteCollection(), $this->app->make(RouteActionFactoryInterface::class));
            (new ApiRouteList())->loadRoutes($private);
            $collections[] = $private->getRoutes();
        }
        $this->routes = [];
        foreach ($collections as $collection) {
            foreach ($collection->all() as $route) {
                $path = trim($route->getPath(), '/');
                if (!$route instanceof Route || !str_starts_with($path, self::API_PREFIX)) {
                    continue;
                }
                foreach ($route->getMethods() as $method) {
                    $this->routes += [self::key($method, $path) => $route];
                }
            }
        }

        return $this->routes;
    }

    /**
     * The operations of the OpenAPI specification, as plain data. Building the specification scans
     * the annotations of the API classes, so the result is cached for a few minutes.
     *
     * @return array<int, array>
     */
    private function getOperations(): array
    {
        $cache = $this->app->make('cache/expensive');
        $item = $cache->getItem(self::CACHE_KEY);
        if (!$item->isMiss()) {
            $operations = $item->get();
            if (is_array($operations)) {
                return $operations;
            }
        }
        $operations = $this->buildOperations();
        $cache->save($item->set($operations)->expiresAfter(self::CACHE_TTL));

        return $operations;
    }

    private function buildOperations(): array
    {
        $spec = json_decode($this->app->make(SpecGenerator::class)->getSpec()->toJson(), true);
        if (!is_array($spec)) {
            return [];
        }
        $operations = [];
        $names = [];
        foreach ((array) ($spec['paths'] ?? []) as $path => $pathItem) {
            $path = trim((string) $path, '/');
            if (!is_array($pathItem) || !str_starts_with($path, self::API_PREFIX)) {
                continue;
            }
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                $operation = $pathItem[$method] ?? null;
                if (!is_array($operation)) {
                    continue;
                }
                $built = $this->buildOperation($spec, strtoupper($method), $path, $operation, (array) ($pathItem['parameters'] ?? []));
                if ($built === null) {
                    continue;
                }
                $name = $built['name'];
                for ($i = 2; isset($names[$name]); $i++) {
                    $name = substr($built['name'], 0, 60) . '_' . $i;
                }
                $names[$name] = true;
                $built['name'] = $name;
                $operations[] = $built;
            }
        }

        return $operations;
    }

    private function buildOperation(array $spec, string $method, string $path, array $operation, array $pathParameters): ?array
    {
        $properties = [];
        $required = [];
        $pathParams = [];
        $queryParams = [];
        foreach (array_merge($pathParameters, (array) ($operation['parameters'] ?? [])) as $parameter) {
            $parameter = $this->resolve($parameter, $spec);
            $name = $parameter['name'] ?? null;
            $in = $parameter['in'] ?? null;
            if (!is_string($name) || $name === 'body' || !in_array($in, ['path', 'query'], true)) {
                continue;
            }
            $schema = is_array($parameter['schema'] ?? null) ? $parameter['schema'] : ['type' => 'string'];
            if (isset($parameter['description']) && !isset($schema['description'])) {
                $schema['description'] = (string) $parameter['description'];
            }
            $properties[$name] = $schema;
            if ($in === 'path') {
                $pathParams[] = $name;
                $required[] = $name;
            } else {
                $queryParams[$name] = ($parameter['explode'] ?? true) === false;
                if (!empty($parameter['required'])) {
                    $required[] = $name;
                }
            }
        }
        preg_match_all('/\{([^}]+)\}/', $path, $matches);
        foreach ($matches[1] as $name) {
            if (!in_array($name, $pathParams, true)) {
                $properties[$name] = ['type' => 'string'];
                $pathParams[] = $name;
                $required[] = $name;
            }
        }

        $body = null;
        $bodyRequired = false;
        if (isset($operation['requestBody'])) {
            $requestBody = $this->resolve($operation['requestBody'], $spec);
            $content = (array) ($requestBody['content'] ?? []);
            $type = null;
            foreach (['application/json', 'application/x-www-form-urlencoded', 'multipart/form-data'] as $candidate) {
                if (isset($content[$candidate])) {
                    $type = $candidate;
                    break;
                }
            }
            if ($type === null) {
                return null;
            }
            $schema = is_array($content[$type]['schema'] ?? null) ? $content[$type]['schema'] : ['type' => 'object'];
            if (str_contains((string) json_encode($schema), '"binary"')) {
                // File uploads cannot be passed as JSON arguments.
                return null;
            }
            $schema += ['type' => 'object'];
            if (isset($requestBody['description']) && !isset($schema['description'])) {
                $schema['description'] = (string) $requestBody['description'];
            }
            $properties['body'] = $schema;
            $body = $type === 'application/json' ? 'json' : 'form';
            $bodyRequired = !empty($requestBody['required']);
            if ($bodyRequired) {
                $required[] = 'body';
            }
        }

        $summary = trim((string) ($operation['summary'] ?? ''));
        $description = trim((string) ($operation['description'] ?? ''));
        $operationId = (string) ($operation['operationId'] ?? '');
        $name = $operationId !== '' ? $operationId : strtolower($method) . '_' . substr($path, strlen(self::API_PREFIX));
        $name = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name));
        $name = 'api_' . trim((string) preg_replace('/[^a-z0-9]+/', '_', $name), '_');

        return [
            'key' => self::key($method, $path),
            'method' => $method,
            'path' => $path,
            'name' => substr($name, 0, 64),
            'title' => $summary !== '' ? $summary : $method . ' /' . $path,
            'description' => trim($summary . ($description !== '' && $description !== $summary ? "\n" . $description : '')) ?: $method . ' /' . $path,
            'properties' => $properties,
            'required' => array_values(array_unique($required)),
            'path_params' => $pathParams,
            'query_params' => $queryParams,
            'body' => $body,
            'body_required' => $bodyRequired,
        ];
    }

    /**
     * Replace the "$ref" references to the components of the specification with what they refer to,
     * because a tool schema has to be self-contained.
     */
    private function resolve($node, array $spec, int $depth = 0, array $seen = [])
    {
        if (!is_array($node)) {
            return $node;
        }
        if (isset($node['$ref']) && is_string($node['$ref'])) {
            $ref = $node['$ref'];
            if ($depth >= self::MAX_SCHEMA_DEPTH || in_array($ref, $seen, true) || !str_starts_with($ref, '#/')) {
                return ['type' => 'object'];
            }
            $target = $spec;
            foreach (explode('/', substr($ref, 2)) as $segment) {
                $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
                if (!is_array($target) || !array_key_exists($segment, $target)) {
                    return ['type' => 'object'];
                }
                $target = $target[$segment];
            }
            $seen[] = $ref;

            return $this->resolve($target, $spec, $depth + 1, $seen);
        }
        $result = [];
        foreach ($node as $key => $value) {
            if ($key === 'xml' || $key === 'example' || $key === 'examples') {
                continue;
            }
            $result[$key] = $this->resolve($value, $spec, $depth + 1, $seen);
        }

        return $result;
    }

    private static function key(string $method, string $path): string
    {
        return strtoupper($method) . ' ' . preg_replace('/\{[^}]+\}/', '{}', trim($path, '/'));
    }

    /** @return string[] */
    private static function routeScopes(Route $route): array
    {
        $scopes = $route->getOption('oauth_scopes');
        if (is_string($scopes)) {
            $scopes = preg_split('/[\s,]+/', $scopes) ?: [];
        }

        return array_values(array_filter((array) $scopes, fn ($scope) => is_string($scope) && $scope !== ''));
    }
}
