<?php

declare(strict_types=1);

namespace G\Framework;

use Closure;
use G\Container\Container;
use G\Framework\Exception\FrameworkException;
use G\Framework\Routing\RouteDispatcher;
use G\Http\Emitter\EmitterInterface;
use G\Http\Message\ServerRequestFactory;
use G\Http\Server\RequestHandler;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * The application: an ordered stack of PSR-15 middlewares ending with the RouteDispatcher.
 *
 * handle() keeps no state between two requests, so one instance can serve any number of
 * requests (FrankenPHP worker mode and other long-running servers). Services that do keep a
 * state (an ORM identity map, a current locale...) are reset by reset(), which run() calls
 * after each request.
 */
final class Application implements RequestHandlerInterface
{
    private const int STATUS_BAD_REQUEST = 400;

    private readonly RequestHandler $pipeline;

    /**
     * @param ContainerInterface $container
     * @param list<string|MiddlewareInterface> $middlewares In order of execution: container ids
     *                                                      (class names) or instances.
     * @param array<string, Closure(object): void> $resetters Container id => function receiving
     *                                                      the service to reset after each request.
     *
     * @throws FrameworkException When a middleware cannot be obtained from the container.
     */
    public function __construct(
        private readonly ContainerInterface $container,
        array $middlewares,
        private readonly array $resetters = [],
    ) {
        $dispatcher = $container->get(RouteDispatcher::class);
        if (!$dispatcher instanceof RequestHandlerInterface) {
            throw new FrameworkException(
                "The container entry '" . RouteDispatcher::class . "' is not a RequestHandlerInterface"
            );
        }

        $this->pipeline = new RequestHandler($dispatcher);
        foreach ($middlewares as $middleware) {
            $this->pipeline->addMiddlewares($this->middleware($middleware));
        }
    }

    public function getContainer(): ContainerInterface
    {
        return $this->container;
    }

    /**
     * Runs the request through the middleware stack.
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->pipeline->handle($request);
    }

    /**
     * Handles the request built from the PHP globals (or the given one) and emits the response.
     * Globals that do not make a valid request get an empty 400 response.
     *
     * @throws FrameworkException When the container has no EmitterInterface.
     */
    public function run(?ServerRequestInterface $request = null): void
    {
        $emitter = $this->container->get(EmitterInterface::class);
        if (!$emitter instanceof EmitterInterface) {
            throw new FrameworkException(
                "The container entry '" . EmitterInterface::class . "' is not an EmitterInterface"
            );
        }

        try {
            $emitter->emit($this->respond($request));
        } finally {
            $this->reset();
        }
    }

    /**
     * No middleware runs yet when the request is built: a malformed one (an invalid method
     * for instance) must not end as an uncaught exception that any client could cause.
     */
    private function respond(?ServerRequestInterface $request): ResponseInterface
    {
        try {
            $request ??= ServerRequestFactory::createServerRequestFromGlobals();
        } catch (InvalidArgumentException) {
            $factory = $this->container->get(ResponseFactoryInterface::class);
            assert($factory instanceof ResponseFactoryInterface);

            return $factory->createResponse(self::STATUS_BAD_REQUEST);
        }

        return $this->handle($request);
    }

    /**
     * Resets the services declared in config/reset.php, so that the next request served by this
     * application does not inherit their state. run() calls it after each request; call it
     * yourself after handle() in a custom loop.
     *
     * With the container of the framework, a service that was not built during the request is
     * skipped (it is never built just to be reset). Another PSR-11 container cannot tell, so its
     * services are always fetched.
     *
     * A failing reset does not prevent the others: the first error is thrown once all are done.
     *
     * @throws Throwable
     */
    public function reset(): void
    {
        $error = null;
        foreach ($this->resetters as $id => $reset) {
            try {
                if ($this->container instanceof Container && !$this->container->isResolved($id)) {
                    continue;
                }

                $service = $this->container->get($id);
                if (is_object($service)) {
                    $reset($service);
                }
            } catch (Throwable $e) {
                $error ??= $e;
            }
        }

        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * @throws FrameworkException
     */
    private function middleware(string|MiddlewareInterface $middleware): MiddlewareInterface
    {
        if ($middleware instanceof MiddlewareInterface) {
            return $middleware;
        }

        if (!$this->container->has($middleware)) {
            throw new FrameworkException(
                "Unknown middleware '$middleware': declare it in config/services.php"
            );
        }

        $instance = $this->container->get($middleware);
        if (!$instance instanceof MiddlewareInterface) {
            throw new FrameworkException("The middleware '$middleware' does not implement MiddlewareInterface");
        }

        return $instance;
    }
}
