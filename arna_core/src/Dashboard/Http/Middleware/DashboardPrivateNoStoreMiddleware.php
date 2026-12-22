<?php
declare(strict_types=1);
namespace MaaleArna\Arna\Core\Dashboard\Http\Middleware;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
final class DashboardPrivateNoStoreMiddleware {
    public function __construct(private readonly ExceptionHandler $exceptions) {}
    public function handle(Request $request, Closure $next): Response {
        try { $response = $next($request); }
        catch (Throwable $exception) { $response = $this->exceptions->render($request, $exception); }
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Vary', 'Authorization, Cookie');
        return $response;
    }
}