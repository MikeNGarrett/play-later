<?php

declare(strict_types=1);

namespace PlayLater\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SessionMiddleware implements MiddlewareInterface
{
    private const GC_MAXLIFETIME = 604800; // 7 days

    public function __construct(
        private readonly string $name,
        private readonly string $savePath,
        private readonly bool $secure,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (session_status() !== \PHP_SESSION_ACTIVE) {
            if (!is_dir($this->savePath) && !@mkdir($this->savePath, 0700, true) && !is_dir($this->savePath)) {
                throw new \RuntimeException(sprintf('Could not create session save path "%s".', $this->savePath));
            }

            ini_set('session.use_strict_mode', '1');
            ini_set('session.gc_maxlifetime', (string) self::GC_MAXLIFETIME);

            session_save_path($this->savePath);
            session_name($this->name);
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'domain' => '',
                'secure' => $this->secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);

            session_start();
        }

        return $handler->handle($request);
    }
}
