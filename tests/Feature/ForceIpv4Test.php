<?php

use App\Http\Client\ForceIpv4;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

function forceIpv4OptionsSentTo(string $url): array
{
    $sent = [];
    $handler = function ($request, array $options) use (&$sent) {
        $sent = $options;

        return Create::promiseFor(new Response(200));
    };

    ForceIpv4::middleware()($handler)(new Request('POST', $url), ['timeout' => 60])->wait();

    return $sent;
}

it('calls Gemini over IPv4 only', function () {
    expect(forceIpv4OptionsSentTo('https://generativelanguage.googleapis.com/v1beta/interactions'))
        ->toMatchArray(['force_ip_resolve' => 'v4', 'timeout' => 60]);
});

it('leaves the calls to other hosts alone', function () {
    expect(forceIpv4OptionsSentTo('https://api.tomtom.com/routing'))->not->toHaveKey('force_ip_resolve');
});

it('takes the hosts from the configuration', function () {
    config(['services.ipv4_only_hosts' => 'api.tomtom.com, example.org']);

    expect(forceIpv4OptionsSentTo('https://API.tomtom.com/routing'))->toHaveKey('force_ip_resolve', 'v4')
        ->and(forceIpv4OptionsSentTo('https://generativelanguage.googleapis.com/v1beta/interactions'))->not->toHaveKey('force_ip_resolve');
});
