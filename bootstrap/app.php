<?php

use App\Http\Middleware\AuditAdminMutation;
use App\Http\Middleware\AuthorizeAdminRoute;
use App\Http\Middleware\EnsureActiveAdmin;
use App\Http\Middleware\EnsureAdminAbility;
use App\Http\Middleware\EnsureCustomerVmAccess;
use App\Http\Middleware\EnsurePortalHost;
use App\Http\Middleware\EnsureResellerActive;
use App\Http\Middleware\EnsureUserRole;
use App\Http\Middleware\LogApiRequest;
use App\Http\Middleware\MeteringInventoryAuth;
use App\Http\Middleware\NoStoreResponse;
use App\Models\ApiRequestLog;
use App\Services\Domains\DomainProviderBusy;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR,
        );

        $middleware->alias([
            'portal.host' => EnsurePortalHost::class,
            'customer.vm.access' => EnsureCustomerVmAccess::class,
            'reseller.active' => EnsureResellerActive::class,
            'role' => EnsureUserRole::class,
            'admin.active' => EnsureActiveAdmin::class,
            'admin.ability' => EnsureAdminAbility::class,
            'admin.route-access' => AuthorizeAdminRoute::class,
            'admin.audit' => AuditAdminMutation::class,
            'api.audit' => LogApiRequest::class,
            'metering.inventory.auth' => MeteringInventoryAuth::class,
            'no-store' => NoStoreResponse::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'wallet/payments/*/callback',
        ]);

        $middleware->redirectGuestsTo(function (Request $request) {
            $adminDomain = config('portals.admin.domain');
            $portal = $adminDomain && $request->getHost() === $adminDomain ? 'admin' : 'customer';

            return '/'.trim(config("portals.$portal.login_path"), '/');
        });

        $middleware->redirectUsersTo(function (Request $request) {
            $adminDomain = config('portals.admin.domain');
            $portal = $adminDomain && $request->getHost() === $adminDomain ? 'admin' : 'customer';

            return '/'.trim(config("portals.$portal.home_path"), '/');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (DomainProviderBusy $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage(), 'retry_after' => $exception->retryAfter], 429)
                    ->header('Retry-After', (string) $exception->retryAfter)->header('Cache-Control', 'no-store');
            }

            return back()->withInput()->withErrors(['domain' => $exception->getMessage()]);
        });
        $exceptions->render(function (RuntimeException $exception, Request $request) {
            if ($request->routeIs('marketing.domains.check') && ! $exception instanceof HttpExceptionInterface) {
                report($exception);

                return response()->json(['message' => 'در حال حاضر بررسی دامنه امکان‌پذیر نیست. کمی بعد دوباره تلاش کنید.'], 503)
                    ->header('Cache-Control', 'no-store');
            }
        });
        $exceptions->dontFlash([
            'code',
            'promotion_code',
            'smtp_password',
            'domain_reseller_token',
            'irpower_api_key',
            'login_password',
            'login_password_confirmation',
        ]);
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $request->is('api/*')
            || $request->routeIs('marketing.domains.check')
            || ($request->routeIs('customer.domains.*', 'customer.alias.*.customer.domains.*') && $request->expectsJson()));
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            if (! $request->is('api/v1/*') || ! $response instanceof JsonResponse) {
                return $response;
            }

            $body = $response->getData(true);
            $status = $response->getStatusCode();
            if ($status < 400 || isset($body['error']['code'])) {
                return $response;
            }

            $code = match ($status) {
                403 => 'forbidden',
                404 => 'not_found',
                409 => 'conflict',
                422 => 'validation_error',
                429 => 'rate_limited',
                default => $status >= 500 ? 'server_error' : 'request_failed',
            };
            $message = $status >= 500 ? 'The request could not be completed.' : (($body['message'] ?? null) ?: (Response::$statusTexts[$status] ?? 'Request failed.'));
            $body = $status >= 500 ? ['message' => $message] : $body;
            $body['error'] = ['code' => $code, 'message' => $message];
            if (isset($body['errors'])) {
                $body['error']['fields'] = $body['errors'];
            }
            $requestId = $request->attributes->get('api_request_id') ?: (string) Str::uuid();
            $body['meta']['request_id'] = $requestId;

            return $response->setData($body)->header('X-Request-Id', $requestId);
        });
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $requestId = $request->attributes->get('api_request_id') ?: (string) Str::uuid();

            if (! $request->attributes->get('api_audit_recorded')) {
                ApiRequestLog::create([
                    'request_id' => $requestId,
                    'method' => $request->method(),
                    'route' => $request->route()?->uri(),
                    'status_code' => 401,
                    'failure_type' => 'authentication',
                    'ip_address' => $request->ip(),
                    'user_agent' => Str::limit((string) $request->userAgent(), 1000),
                    'query' => $request->query(),
                ]);
            }

            return response()->json([
                'error' => ['code' => 'unauthenticated', 'message' => 'A valid bearer token is required.'],
                'meta' => ['request_id' => $requestId],
            ], 401);
        });
    })->create();
