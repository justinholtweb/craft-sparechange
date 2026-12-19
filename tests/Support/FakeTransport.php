<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Tests\Support;

use JustinHoltWeb\SpareChange\Gateways\Http\HttpResponse;
use JustinHoltWeb\SpareChange\Gateways\Http\TransportInterface;

/**
 * Every gateway request in the suite goes through this: routes answer with canned Stripe/PayPal
 * responses and every request is recorded, so tests assert what would have been sent. The suite
 * never calls a real payment API.
 */
class FakeTransport implements TransportInterface
{
    /** @var list<array{method:string,url:string,options:array<string,mixed>}> */
    public array $requests = [];

    /** @var list<array{0:string,1:string,2:callable}> */
    private array $routes = [];

    /** @param callable|array<string,mixed> $response (url, options) => HttpResponse|array, or a JSON body */
    public function on(string $method, string $pattern, callable|array $response, int $status = 200): void
    {
        $this->routes[] = [$method, $pattern, is_callable($response)
            ? $response
            : static fn () => new HttpResponse($status, (string) json_encode($response))];
    }

    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];

        foreach (array_reverse($this->routes) as [$m, $pattern, $handler]) {
            if ($m === $method && preg_match($pattern, $url)) {
                $result = $handler($url, $options);

                return $result instanceof HttpResponse ? $result : new HttpResponse(200, (string) json_encode($result));
            }
        }

        return new HttpResponse(404, (string) json_encode(['error' => ['message' => "No fake route for $method $url"]]));
    }

    /** @return array{method:string,url:string,options:array<string,mixed>}|null */
    public function last(string $pattern): ?array
    {
        foreach (array_reverse($this->requests) as $request) {
            if (preg_match($pattern, $request['url'])) {
                return $request;
            }
        }

        return null;
    }

    public function count(string $pattern): int
    {
        return count(array_filter($this->requests, static fn (array $r) => (bool) preg_match($pattern, $r['url'])));
    }
}
