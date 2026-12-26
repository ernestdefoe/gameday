<?php

namespace ErnestDefoe\Gameday\Tests\integration\service;

use ErnestDefoe\Gameday\Service\ShareCard;
use Flarum\Testing\integration\TestCase;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;

/** Where the request for a team's logo goes, and how much is taken of it. */
class CrestDownloadTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-picks', 'ernestdefoe-gameday');
    }

    private function card(?Response $answer = null): ShareCard
    {
        // A server that sends this, its body in pieces as cURL does it.
        $handler = function (RequestInterface $request, array $options) use ($answer) {
            $this->asked[] = $options;
            foreach (str_split((string) $answer->getBody(), 16384) as $part) {
                if ($options['sink']->write($part) !== strlen($part)) {
                    return Create::rejectionFor(new RequestException('Failed writing', $request));
                }
            }

            return Create::promiseFor($answer);
        };

        return $this->app()->getContainer()->make(ShareCard::class, $answer ? ['handler' => $handler] : []);
    }

    private function fetch(string $url, Response $answer): ?string
    {
        $this->asked = [];

        return (new \ReflectionMethod(ShareCard::class, 'fetchPublic'))->invoke($this->card($answer), $url, 100000);
    }

    #[Test]
    public function the_connection_goes_to_the_address_that_was_checked()
    {
        $this->assertSame('logo', $this->fetch('https://1.1.1.1/a.png', new Response(200, [], 'logo')));
        $this->assertSame(['1.1.1.1:443:1.1.1.1'], $this->asked[0]['curl'][CURLOPT_RESOLVE]);
        $this->assertSame('', $this->asked[0]['proxy']);
        $this->assertArrayNotHasKey('stream', $this->asked[0]);

        // PHP's streams, which Guzzle may choose by itself, ignore that address.
        $this->assertInstanceOf(CurlHandler::class, (new \ReflectionProperty(ShareCard::class, 'handler'))->getValue($this->card()));
    }

    #[Test]
    public function neither_a_redirect_nor_too_large_a_logo_is_taken()
    {
        $this->assertNull($this->fetch('https://1.1.1.1/a.png', new Response(302, ['Location' => 'https://127.0.0.1/'], 'x')));
        $this->assertCount(1, $this->asked);
        $this->assertFalse($this->asked[0]['allow_redirects']);

        $this->assertSame(100000, strlen((string) $this->fetch('https://1.1.1.1/a.png', new Response(200, [], str_repeat('a', 100000)))));
        $this->assertNull($this->fetch('https://1.1.1.1/a.png', new Response(200, [], str_repeat('a', 100001))));
    }

    #[Test]
    public function only_public_addresses_are_asked()
    {
        foreach (['example.com.', '127.0.0.1', '0177.0.0.1', '10.0.0.1', '100.64.0.1', '168.63.129.16', '169.254.169.254', '192.0.2.1', '198.18.0.1', '224.0.0.1', '[::1]', '[::ffff:127.0.0.1]', '[64:ff9b::7f00:1]', '[2001::1]', '[2002:7f00:1::]', '[3fff::1]', '[5f00::1]', '[fc00::1]', '[fec0::1]', '[ff02::1]'] as $host) {
            $this->assertNull($this->fetch("https://$host/a.png", new Response(200, [], 'x')), $host);
            $this->assertCount(0, $this->asked, $host);
        }
    }
}
