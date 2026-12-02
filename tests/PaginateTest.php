<?php

declare(strict_types=1);

use Componenta\Http\ResourcePaginator;
use Componenta\Interceptor\CallableContext;
use Componenta\Interceptor\CallableContextInterface;
use Componenta\Interceptor\ContextHandlerInterface;
use Componenta\Interceptor\Http\Paginate;
use Componenta\Interceptor\Scope;
use Componenta\Stdlib\Paginator;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;

final class PaginateFixedResultHandler implements ContextHandlerInterface
{
    public int $calls = 0;

    public function __construct(private readonly mixed $result) {}

    public function handle(CallableContextInterface $context): mixed
    {
        ++$this->calls;
        return $this->result;
    }
}

it('wraps paginator into HTTP resource paginator', function () {
    $paginator = new Paginator(['a', 'b'], limit: 2, offset: 2, totalCount: 6);
    $request = new ServerRequest('GET', '/posts?limit=2&offset=2');
    $context = (new CallableContext(static fn() => null))
        ->withAttribute(ServerRequestInterface::class, $request);
    $interceptor = new Paginate();

    $result = $interceptor->intercept($context, new PaginateFixedResultHandler($paginator));

    expect($result)->toBeInstanceOf(ResourcePaginator::class)
        ->and($result->toArray())->toMatchArray([
            'count' => 6,
            'range' => [3, 4],
            'page' => 2,
            'results' => ['a', 'b'],
        ])
        ->and($result->toArray()['prev'])->toBe('/posts?limit=2')
        ->and($result->toArray()['next'])->toContain('offset=4');
});

it('returns non-paginator result unchanged', function () {
    $context = new CallableContext(static fn() => null);
    $interceptor = new Paginate();

    $result = $interceptor->intercept($context, new PaginateFixedResultHandler(['items' => []]));

    expect($result)->toBe(['items' => []]);
});

it('preserves the original HTTP response and calls the continuation once', function () {
    $response = new Response(202, ['Link' => '<https://api.example.test/help>; rel="help"'], 'accepted');
    $handler = new PaginateFixedResultHandler($response);
    $context = new CallableContext(static fn() => null);

    expect((new Paginate())->intercept($context, $handler))->toBe($response)
        ->and($handler->calls)->toBe(1);
});

it('uses the request URI and paginator limit for selected metadata', function () {
    $item = new stdClass();
    $paginator = new Paginator(['item' => $item], limit: 2, offset: 2, totalCount: 6);
    $uri = 'https://api.example.test:8443/posts?filter=recent&limit=5&offset=2';
    $request = new ServerRequest('GET', $uri);
    $context = (new CallableContext(static fn() => null))->withAttribute(ServerRequestInterface::class, $request);
    $handler = new PaginateFixedResultHandler($paginator);

    $result = (new Paginate(Paginate::FIELD_COUNT, Paginate::FIELD_NEXT))->intercept($context, $handler);

    expect($result)->toBeInstanceOf(ResourcePaginator::class)
        ->and($result->toArray())->toBe([
            'count' => 6,
            'next' => 'https://api.example.test:8443/posts?filter=recent&limit=2&offset=4',
            'results' => ['item' => $item],
        ])
        ->and((string) $request->getUri())->toBe($uri)
        ->and($handler->calls)->toBe(1);
});

it('requires request attribute for paginator results', function () {
    $context = new CallableContext(static fn() => null);
    $interceptor = new Paginate();
    $paginator = new Paginator(['a']);

    expect(fn() => $interceptor->intercept($context, new PaginateFixedResultHandler($paginator)))
        ->toThrow(LogicException::class, ServerRequestInterface::class);
});

it('rejects a request attribute of the wrong type', function () {
    $context = (new CallableContext(static fn() => null))
        ->withAttribute(ServerRequestInterface::class, new stdClass());
    $handler = new PaginateFixedResultHandler(new Paginator(['a']));

    expect(fn() => (new Paginate())->intercept($context, $handler))
        ->toThrow(LogicException::class, ServerRequestInterface::class)
        ->and($handler->calls)->toBe(1);
});

it('loads the audited implementation from the package source', function () {
    expect((new ReflectionClass(Paginate::class))->getFileName())
        ->toBe(realpath(dirname(__DIR__) . '/src/Paginate.php'));
});

it('declares HTTP scope', function () {
    expect((new Paginate())->scopes->contains(Scope::HTTP))->toBeTrue();
});
