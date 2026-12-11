<?php

namespace App\Support\Scramble;

use App\Http\Middleware\TrustBffClient;
use Dedoc\Scramble\Configuration\OperationTransformers;
use Dedoc\Scramble\Configuration\SecurityDocumentationContext;
use Dedoc\Scramble\Contracts\SecurityDocumentationStrategy;
use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityRequirement;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;

/**
 * Derives OpenAPI security schemes, per-operation security requirements, and BFF/webhook
 * transport headers from each route's middleware stack.
 */
class ApiSecurityStrategy implements SecurityDocumentationStrategy
{
    public const string BFF_SCHEME = 'bffSecret';

    public const string BEARER_SCHEME = 'bearer';

    public function __construct(private readonly Router $router) {}

    public function configure(SecurityDocumentationContext $context): GeneratorConfig
    {
        return $context->config
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                $openApi->components
                    ->addSecurityScheme(
                        self::BFF_SCHEME,
                        SecurityScheme::apiKey('header', 'X-BFF-Secret')
                            ->as(self::BFF_SCHEME)
                            ->setDescription('Shared secret authenticating requests from the Next.js BFF.'),
                    )
                    ->addSecurityScheme(
                        self::BEARER_SCHEME,
                        SecurityScheme::http('bearer')
                            ->as(self::BEARER_SCHEME)
                            ->setDescription('Laravel Sanctum personal access token sent by the Next.js BFF.'),
                    );
            })
            ->withOperationTransformers(function (OperationTransformers $transformers): void {
                $transformers->append(fn (Operation $operation, RouteInfo $routeInfo) => $this->applyOperationSecurity($operation, $routeInfo));
            });
    }

    private function applyOperationSecurity(Operation $operation, RouteInfo $routeInfo): void
    {
        $middleware = $this->router->gatherRouteMiddleware($routeInfo->route);
        $hasBff = $this->hasBffMiddleware($middleware);
        $hasSanctum = $this->hasSanctumMiddleware($middleware);

        $requirements = [];

        if ($hasBff) {
            $requirements[self::BFF_SCHEME] = [];
            $this->addHeaderIfMissing(
                $operation,
                'X-Client-IP',
                false,
                'Shopper IP forwarded by the Next.js BFF for rate limiting and logging (trusted only when X-BFF-Secret is valid).',
            );
        } elseif ($this->isWebhookRoute($routeInfo->route)) {
            $this->addHeaderIfMissing(
                $operation,
                'Stripe-Signature',
                true,
                'Stripe webhook signature header verified before processing the event.',
            );
        }

        if ($hasSanctum) {
            $requirements[self::BEARER_SCHEME] = [];
        }

        // A single SecurityRequirement object with multiple keys requires all of them (logical AND).
        $operation->security = $requirements === []
            ? []
            : [new SecurityRequirement($requirements)];
    }

    /**
     * @param  array<int, mixed>  $middleware
     */
    private function hasBffMiddleware(array $middleware): bool
    {
        return collect($middleware)->contains(
            fn (mixed $item): bool => $item === TrustBffClient::class || $item === 'bff'
        );
    }

    /**
     * @param  array<int, mixed>  $middleware
     */
    private function hasSanctumMiddleware(array $middleware): bool
    {
        return collect($middleware)->contains(
            fn (mixed $item): bool => is_string($item) && Str::is([
                Authenticate::class,
                Authenticate::class.':*',
                'auth',
                'auth:*',
            ], $item)
        );
    }

    private function isWebhookRoute(Route $route): bool
    {
        return Str::startsWith($route->uri(), 'api/webhooks/');
    }

    private function addHeaderIfMissing(Operation $operation, string $name, bool $required, string $description): void
    {
        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter && $parameter->in === 'header' && strcasecmp($parameter->name, $name) === 0) {
                return;
            }
        }

        $operation->addParameters([
            Parameter::make($name, 'header')
                ->required($required)
                ->setSchema(Schema::fromType(new StringType))
                ->description($description),
        ]);
    }
}
