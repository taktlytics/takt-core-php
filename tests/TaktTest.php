<?php

namespace Vskstudio\Takt\Tests;

use Http\Mock\Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vskstudio\Takt\Options;
use Vskstudio\Takt\Revenue;
use Vskstudio\Takt\Takt;

final class TaktTest extends TestCase
{
    private function makeClient(Client $mock): Takt
    {
        $psr17 = new Psr17Factory();
        return new Takt(
            endpoint: 'https://takt.example.com',
            domain: 'example.com',
            apiKey: 'k_test',
            httpClient: $mock,
            requestFactory: $psr17,
            streamFactory: $psr17,
        );
    }

    public function test_event_posts_raw_payload_with_bearer(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $takt = $this->makeClient($mock);

        $takt->event('Signup', ['plan' => 'pro'], new Revenue('29.00', 'EUR'), 'https://example.com/p');

        $req = self::lastRequest($mock);
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('https://takt.example.com/api/event', (string) $req->getUri());
        $this->assertSame('Bearer k_test', $req->getHeaderLine('Authorization'));
        $body = (array) json_decode((string) $req->getBody(), true);
        $this->assertSame('Signup', $body['n']);
        $this->assertSame('example.com', $body['d']);
        $this->assertSame('https://example.com/p', $body['u']);
        $this->assertSame(['plan' => 'pro'], $body['p']);
        $this->assertSame(['a' => '29.00', 'c' => 'EUR'], $body['$']);
        $this->assertSame('', $body['r']);
        $this->assertArrayNotHasKey('w', $body);
    }

    public function test_referrer_is_forwarded_when_provided(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $takt = $this->makeClient($mock);

        $takt->event('Signup', [], null, 'https://example.com/p', 'https://news.example/');

        $body = (array) json_decode((string) self::lastRequest($mock)->getBody(), true);
        $this->assertSame('https://news.example/', $body['r']);
    }

    public function test_forwards_ip_and_user_agent(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $takt = $this->makeClient($mock)->withVisitor('203.0.113.7', 'Mozilla/5.0');
        $takt->pageview('https://example.com/');

        $req = self::lastRequest($mock);
        $this->assertSame('203.0.113.7', $req->getHeaderLine('X-Forwarded-For'));
        $this->assertSame('Mozilla/5.0', $req->getHeaderLine('User-Agent'));
    }

    public function test_strips_crlf_from_forwarded_headers(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $takt = $this->makeClient($mock)->withVisitor(
            "203.0.113.7\r\nX-Injected: 1",
            "Evil\r\nSet-Cookie: a=b",
        );
        $takt->pageview('https://example.com/');

        $req = self::lastRequest($mock);
        $this->assertSame('203.0.113.7X-Injected: 1', $req->getHeaderLine('X-Forwarded-For'));
        $this->assertSame('EvilSet-Cookie: a=b', $req->getHeaderLine('User-Agent'));
        $this->assertFalse($req->hasHeader('X-Injected'));
        $this->assertFalse($req->hasHeader('Set-Cookie'));
    }

    public function test_strict_mode_throws_on_non_202(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(401));
        $takt = $this->makeClient($mock)->strict();

        $this->expectException(\RuntimeException::class);
        $takt->event('X');
    }

    public function test_default_mode_swallows_errors(): void
    {
        $this->expectNotToPerformAssertions();
        $mock = new Client();
        $mock->addException(new \RuntimeException('network down'));
        $takt = $this->makeClient($mock);

        $takt->event('X');
    }

    public function test_non_string_props_are_coerced(): void
    {
        $mock = new \Http\Mock\Client();
        $mock->addResponse(new \Nyholm\Psr7\Response(202));
        $takt = $this->makeClient($mock);
        $takt->event('Buy', ['count' => 3, 'paid' => true]);
        $body = (array) json_decode((string) self::lastRequest($mock)->getBody(), true);
        $this->assertSame(['count' => '3', 'paid' => '1'], $body['p']);
    }

    public function test_url_falls_back_to_the_site_home_when_omitted(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $takt = $this->makeClient($mock);

        $takt->event('Signup');

        $body = (array) json_decode((string) self::lastRequest($mock)->getBody(), true);
        $this->assertSame('https://example.com/', $body['u']);
    }

    public function test_blank_url_falls_back_to_the_site_home(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $takt = $this->makeClient($mock);

        $takt->event('Signup', [], null, '   ');

        $body = (array) json_decode((string) self::lastRequest($mock)->getBody(), true);
        $this->assertSame('https://example.com/', $body['u']);
    }

    public function test_domain_already_carrying_a_scheme_is_not_prefixed_twice(): void
    {
        $psr17 = new Psr17Factory();
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $takt = new Takt(
            endpoint: 'https://takt.example.com',
            domain: 'https://example.com',
            httpClient: $mock,
            requestFactory: $psr17,
            streamFactory: $psr17,
        );

        $takt->event('Signup');

        $body = (array) json_decode((string) self::lastRequest($mock)->getBody(), true);
        $this->assertSame('https://example.com/', $body['u']);
    }

    public function test_referrer_stays_empty_when_omitted(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $takt = $this->makeClient($mock);

        $takt->event('Signup');

        $body = (array) json_decode((string) self::lastRequest($mock)->getBody(), true);
        $this->assertSame('', $body['r']);
    }

    /**
     * @return iterable<string,array{string,string}>
     */
    public static function endpointForms(): iterable
    {
        yield 'origin' => ['https://takt.example.com', 'https://takt.example.com/api/event'];
        yield 'origin with trailing slash' => ['https://takt.example.com/', 'https://takt.example.com/api/event'];
        yield 'full collect url' => ['https://takt.example.com/api/event', 'https://takt.example.com/api/event'];
        yield 'full collect url with trailing slash' => ['https://takt.example.com/api/event/', 'https://takt.example.com/api/event'];
        yield 'hosted origin' => [Options::HOSTED_ORIGIN, Options::HOSTED_ENDPOINT];
        yield 'hosted endpoint' => [Options::HOSTED_ENDPOINT, Options::HOSTED_ENDPOINT];
    }

    #[DataProvider('endpointForms')]
    public function test_endpoint_accepts_both_origin_and_full_collect_url(string $endpoint, string $expected): void
    {
        $psr17 = new Psr17Factory();
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $takt = new Takt(
            endpoint: $endpoint,
            domain: 'example.com',
            httpClient: $mock,
            requestFactory: $psr17,
            streamFactory: $psr17,
        );

        $takt->pageview('https://example.com/');

        $this->assertSame($expected, (string) self::lastRequest($mock)->getUri());
    }

    /** @return iterable<string,array{string}> */
    public static function insecureEndpoints(): iterable
    {
        yield 'plain http origin' => ['http://takt.example.com'];
        yield 'plain http collect url' => ['http://takt.example.com/api/event'];
        yield 'uppercase scheme' => ['HTTP://takt.example.com'];
        yield 'loopback name as subdomain' => ['http://localhost.example.com'];
        yield 'loopback prefix of a public ip' => ['http://127.0.0.1.example.com'];
        yield 'public ip' => ['http://203.0.113.7'];
        yield 'localhost' => ['http://localhost'];
        yield 'localhost with port' => ['http://localhost:8000'];
        yield 'ipv4 loopback' => ['http://127.0.0.1:8000'];
        yield 'ipv4 loopback block' => ['http://127.8.9.10'];
        yield 'ipv6 loopback' => ['http://[::1]:8000'];
        yield 'ftp scheme' => ['ftp://takt.example.com'];
        yield 'port out of range' => ['http://evil.com:99999'];
        yield 'http without host' => ['http:///evil.com'];
        yield 'https without host' => ['https:evil.com'];
        yield 'protocol relative host' => ['//evil.com'];
        yield 'protocol relative host with path' => ['//evil.com/api/event'];
        yield 'backslash host' => ['\\\\evil.com/api/event'];
        yield 'bare host' => ['evil.com/api/event'];
        yield 'tab then protocol relative host' => ["/\tevil.com/api/event"];
    }

    #[DataProvider('insecureEndpoints')]
    public function test_constructor_refuses_non_https_endpoint(string $endpoint): void
    {
        $mock = new Client();
        $psr17 = new Psr17Factory();
        try {
            $takt = new Takt(
                endpoint: $endpoint,
                domain: 'example.com',
                apiKey: 'k_secret',
                httpClient: $mock,
                requestFactory: $psr17,
                streamFactory: $psr17,
            );
            $takt->pageview('https://example.com/');
        } catch (\InvalidArgumentException) {
        }

        $this->assertCount(0, $mock->getRequests());
    }

    /** @return iterable<string,array{string,string}> */
    public static function httpsLoopbackEndpoints(): iterable
    {
        yield 'localhost' => ['https://localhost', 'https://localhost/api/event'];
        yield 'localhost with port' => ['https://localhost:8000', 'https://localhost:8000/api/event'];
        yield 'ipv4 loopback' => ['https://127.0.0.1:8000', 'https://127.0.0.1:8000/api/event'];
        yield 'ipv6 loopback' => ['https://[::1]:8000', 'https://[::1]:8000/api/event'];
    }

    #[DataProvider('httpsLoopbackEndpoints')]
    public function test_constructor_accepts_https_on_loopback(string $endpoint, string $expected): void
    {
        $psr17 = new Psr17Factory();
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $takt = new Takt(
            endpoint: $endpoint,
            domain: 'example.com',
            apiKey: 'k_test',
            httpClient: $mock,
            requestFactory: $psr17,
            streamFactory: $psr17,
        );

        $takt->pageview('https://example.com/');

        $this->assertSame($expected, (string) self::lastRequest($mock)->getUri());
    }

    /** @param list<string> $redactRoutes */
    private function makeRedactingClient(Client $mock, array $redactRoutes): Takt
    {
        $psr17 = new Psr17Factory();

        return new Takt(
            endpoint: 'https://takt.example.com',
            domain: 'example.com',
            httpClient: $mock,
            requestFactory: $psr17,
            streamFactory: $psr17,
            redactRoutes: $redactRoutes,
        );
    }

    private static function lastRequest(Client $mock): RequestInterface
    {
        $request = $mock->getLastRequest();
        if (!$request instanceof RequestInterface) {
            throw new \LogicException("no request was recorded");
        }

        return $request;
    }

    /** @return array<mixed> */
    private static function lastBody(Client $mock): array
    {
        return (array) json_decode((string) self::lastRequest($mock)->getBody(), true);
    }

    public function test_redact_routes_rewrites_url_and_same_origin_referrer(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, ['/verify/{token}'])
            ->pageview('https://example.com/verify/abc?x=1', 'https://example.com/verify/old');

        $body = self::lastBody($mock);
        $this->assertSame('https://example.com/verify/{token}', $body['u']);
        $this->assertSame('https://example.com/verify/{token}', $body['r']);
    }

    public function test_undecodable_page_is_masked_unless_disabled(): void
    {
        $masked = new Client();
        $masked->addResponse(new Response(202));
        $this->makeRedactingClient($masked, ['/orders/[id]'])->pageview('https://example.com/orders/%E9/123');
        $this->assertSame('https://example.com/[redacted]', self::lastBody($masked)['u']);

        $raw = new Client();
        $raw->addResponse(new Response(202));
        $psr17 = new Psr17Factory();
        (new Takt(
            endpoint: 'https://takt.example.com',
            domain: 'example.com',
            httpClient: $raw,
            requestFactory: $psr17,
            streamFactory: $psr17,
            redactRoutes: ['/orders/[id]'],
            redactUndecodablePaths: false,
        ))->pageview('https://example.com/orders/%E9/123');
        $this->assertSame('https://example.com/orders/%E9/123', self::lastBody($raw)['u']);
    }

    public function test_redact_routes_keeps_cross_origin_referrer_and_other_paths(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, ['/verify/[token]'])
            ->event('Signup', [], null, 'https://example.com/pricing', 'https://other.example/verify/abc');

        $body = self::lastBody($mock);
        $this->assertSame('https://example.com/pricing', $body['u']);
        $this->assertSame('https://other.example/verify/abc', $body['r']);
    }

    public function test_route_argument_replaces_the_path_of_one_call(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $mock->addResponse(new Response(202));
        $takt = $this->makeRedactingClient($mock, []);

        $takt->event('Signup', [], null, 'https://example.com/users/42', 'https://example.com/users/41', route: '/users/{id?}');
        $body = self::lastBody($mock);
        $this->assertSame('https://example.com/users/{id}', $body['u']);
        $this->assertSame('https://example.com/', $body['r']);

        $takt->pageview('https://example.com/users/42');
        $this->assertSame('https://example.com/users/42', self::lastBody($mock)['u']);
    }

    public function test_pageview_accepts_a_route(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, [])->pageview('https://example.com/blog/hello', route: '/blog/[slug]');

        $this->assertSame('https://example.com/blog/[slug]', self::lastBody($mock)['u']);
    }

    public function test_route_applies_to_the_site_home_fallback(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, [])->event('Purchase', route: '/checkout/{order}');

        $this->assertSame('https://example.com/checkout/{order}', self::lastBody($mock)['u']);
    }

    public function test_blank_route_falls_back_to_redact_routes(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, ['/verify/[token]'])->pageview('https://example.com/verify/abc', route: '  ');

        $this->assertSame('https://example.com/verify/[token]', self::lastBody($mock)['u']);
    }

    public function test_with_route_sets_a_default_route_that_a_call_can_override(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $mock->addResponse(new Response(202));
        $base = $this->makeRedactingClient($mock, []);
        $takt = $base->withRoute('/users/{id}');

        $takt->pageview('https://example.com/users/42');
        $this->assertSame('https://example.com/users/{id}', self::lastBody($mock)['u']);

        $takt->pageview('https://example.com/users/42', route: '/profile/{id}');
        $this->assertSame('https://example.com/profile/{id}', self::lastBody($mock)['u']);

        $this->assertNotSame($base, $takt);
    }

    public function test_with_route_accepts_a_lazy_resolver(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $mock->addResponse(new Response(202));
        $current = null;
        $takt = $this->makeRedactingClient($mock, [])->withRoute(static function () use (&$current): ?string {
            return $current;
        });

        $takt->pageview('https://example.com/users/42?x=1#h');
        $this->assertSame('https://example.com/[redacted]', self::lastBody($mock)['u']);

        $current = '/users/{id}';
        $takt->pageview('https://example.com/users/42');
        $this->assertSame('https://example.com/users/{id}', self::lastBody($mock)['u']);
    }

    public function test_a_failing_route_resolver_does_not_break_tracking(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, [])
            ->withRoute(static fn (): string => throw new \LogicException('no route'))
            ->event('Viewed', url: 'https://example.com/users/42?x=1#h');

        $body = self::lastBody($mock);
        $this->assertSame('Viewed', $body['n']);
        $this->assertSame('https://example.com/[redacted]', $body['u']);
    }

    /** @return iterable<string, array{\Closure(): ?string}> */
    public static function unusableRouteResolvers(): iterable
    {
        yield 'null' => [static fn (): ?string => null];
        yield 'empty string' => [static fn (): string => ''];
        yield 'blank string' => [static fn (): string => '   '];
        yield 'throws' => [static fn (): string => throw new \LogicException('no route')];
    }

    #[DataProvider('unusableRouteResolvers')]
    public function test_unusable_resolver_masks_the_path_when_no_pattern_covers_it(\Closure $resolver): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, ['/verify/[token]'])
            ->withRoute($resolver)
            ->pageview('https://example.com/users/42?x=1#h');

        $this->assertSame('https://example.com/[redacted]', self::lastBody($mock)['u']);
    }

    #[DataProvider('unusableRouteResolvers')]
    public function test_unusable_resolver_uses_a_covering_redact_route(\Closure $resolver): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, ['/verify/[token]'])
            ->withRoute($resolver)
            ->pageview('https://example.com/verify/abc?x=1#h');

        $this->assertSame('https://example.com/verify/[token]', self::lastBody($mock)['u']);
    }

    public function test_blank_explicit_route_falls_back_to_the_default_resolver(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $mock->addResponse(new Response(202));
        $takt = $this->makeRedactingClient($mock, [])->withRoute('/users/{id}');

        $takt->pageview('https://example.com/users/42', route: '  ');
        $blankRouteBody = self::lastBody($mock);
        $this->assertSame('https://example.com/users/{id}', $blankRouteBody['u']);

        $takt->pageview('https://example.com/users/42', route: '');
        $emptyRouteBody = self::lastBody($mock);
        $this->assertSame('https://example.com/users/{id}', $emptyRouteBody['u']);
    }

    public function test_blank_default_route_leaves_the_url_untouched(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, [])
            ->withRoute('  ')
            ->pageview('https://example.com/users/42?x=1');

        $this->assertSame('https://example.com/users/42?x=1', self::lastBody($mock)['u']);
    }

    public function test_unparsable_page_url_in_redact_routes_mode_is_sent_empty_never_raw(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, ['/users/[id]'])->pageview('/users/42');

        $body = self::lastBody($mock);
        $this->assertSame('', $body['u']);
        $this->assertStringNotContainsString('/users/42', (string) json_encode($body));
    }

    public function test_unparsable_page_url_without_masking_option_is_sent_unchanged(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeClient($mock)->pageview('/cart/42');

        $this->assertSame('/cart/42', self::lastBody($mock)['u']);
    }

    public function test_unparsable_page_url_in_template_mode_is_sent_empty_never_raw(): void
    {
        $mock = new Client();
        $mock->addResponse(new Response(202));
        $this->makeRedactingClient($mock, [])
            ->withRoute('/users/{id}')
            ->pageview('/users/42');

        $body = self::lastBody($mock);
        $this->assertSame('', $body['u']);
        $this->assertStringNotContainsString('/users/42', (string) json_encode($body));
    }
}
