<?php

namespace App\Modules\Notify;

use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

/**
 * The HTTP side shared by all channels: sending, error classification and
 * removal of secrets from anything that ends up in an error.
 */
final readonly class Endpoint
{
    private const int CONNECT_TIMEOUT = 5;

    private const int TOTAL_TIMEOUT = 10;

    /** Longest description from a remote server kept in an error. */
    private const int MAX_DESCRIPTION = 200;

    /** Replies are small; stop reading a server that sends more. */
    private const int MAX_BODY = 64 * 1024;

    /** A server cannot postpone a notification for longer than this. */
    private const int MAX_RETRY_AFTER = 24 * 60 * 60;

    /** URL parts at least this long are scrubbed on their own. */
    private const int MIN_SECRET_PART = 8;

    /** Wrapped, because dump() and (array) casts ignore __debugInfo(). */
    private SensitiveParameterValue $url;

    private SensitiveParameterValue $secrets;

    /**
     * @param  string  $setting  the config key to blame if $url is not usable
     * @param  list<string>  $secrets  more texts to scrub, besides the URL
     *
     * @throws NotifyException
     */
    public function __construct(
        string $channel,
        string $setting,
        #[SensitiveParameter] string $url,
        #[SensitiveParameter] array $secrets = [],
    ) {
        try {
            $uri = (new Uri($url))->withFragment('');
        } catch (MalformedUriException) {
            $uri = new Uri;
        }
        if (! in_array($uri->getScheme(), ['http', 'https'], true) || preg_match('/^[^\s[:cntrl:]]+$/D', $uri->getHost()) !== 1) {
            throw ChannelFactory::invalid($channel, $setting, 'is not a valid http(s) URL');
        }

        $this->url = new SensitiveParameterValue((string) $uri);
        $this->secrets = new SensitiveParameterValue(self::variants($url, $uri, $secrets));
    }

    /** @return array{url: string} */
    public function __debugInfo(): array
    {
        return ['url' => '[redacted]'];
    }

    /**
     * Posts $body as JSON. Any HTTP status is returned; no reply is a temporary failure.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws NotifyException
     */
    public function post(array $body): Response
    {
        $json = json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $received = null;
        // A copy, because the client closes the stream when a transfer fails.
        $arrived = '';
        $stream = Utils::streamFor('');
        $sink = FnStream::decorate($stream, ['write' => function (string $chunk) use ($stream, &$arrived): int {
            if (strlen($arrived) >= self::MAX_BODY) {
                return 0; // Accepting nothing makes the client drop the connection.
            }
            $arrived .= $chunk;

            return $stream->write($chunk);
        }]);

        try {
            return Http::connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TOTAL_TIMEOUT)
                // A redirect could carry the message, or a secret, to another host.
                ->withoutRedirecting()
                ->withUserAgent('rootline')
                ->withOptions([
                    'sink' => $sink,
                    'on_headers' => function (ResponseInterface $response) use (&$received): void {
                        $received = $response;
                    },
                ])
                ->withBody($json, 'application/json')
                ->post($this->url->getValue());
        } catch (Throwable $error) {
            // The status is known and only the body was cut short: what arrived is enough.
            if ($received !== null) {
                return new Response($received->withBody(Utils::streamFor($arrived)));
            }

            // $error must not become `previous`: its message and trace contain the URL.
            throw NotifyException::temporary($this->clean($error->getMessage()));
        }
    }

    /** @throws NotifyException unless the status is 2xx */
    public function check(#[SensitiveParameter] Response $response): void
    {
        if (! $response->successful()) {
            throw $this->failure($response->status(), self::retryAfter($response), $response->body());
        }
    }

    /**
     * Classifies a failed request: 429, 5xx and anything with a wait time are
     * temporary, the rest is permanent.
     */
    public function failure(int $status, ?int $retryAfter, #[SensitiveParameter] string $description): NotifyException
    {
        $description = $this->clean($description);
        $reason = "HTTP {$status}".($description === '' ? '' : ": {$description}");

        return $retryAfter !== null || $status === 429 || $status >= 500
            ? NotifyException::temporary($reason, $retryAfter)
            : NotifyException::permanent($reason);
    }

    /** The `Retry-After` header in seconds. The rarer date form is ignored. */
    public static function retryAfter(#[SensitiveParameter] Response $response): ?int
    {
        $header = trim($response->header('Retry-After'));

        return ctype_digit($header) ? self::wait((int) $header) : null;
    }

    public static function wait(int $seconds): int
    {
        return min($seconds, self::MAX_RETRY_AFTER);
    }

    /**
     * Removes secrets, then shortens. The order matters: cutting first could
     * leave half a secret that no longer matches.
     */
    private function clean(#[SensitiveParameter] string $text): string
    {
        // Ignoring case also covers `%3a` for `%3A`.
        $scrubbed = str_ireplace($this->secrets->getValue(), '[redacted]', $text);

        return TextComposer::truncate(TextComposer::oneLine($scrubbed), self::MAX_DESCRIPTION);
    }

    /**
     * Every text to scrub, longest first, so a whole URL is replaced before its parts.
     *
     * @param  list<string>  $secrets
     * @return list<string>
     */
    private static function variants(
        #[SensitiveParameter] string $url,
        #[SensitiveParameter] Uri $uri,
        #[SensitiveParameter] array $secrets,
    ): array {
        // A server may echo only part of the URL, or escape its slashes.
        $parts = array_filter(
            [
                ...explode('/', $uri->getPath()),
                ...preg_split('/[&=]/', $uri->getQuery()),
                ...explode(':', $uri->getUserInfo(), 2),
            ],
            fn (string $part): bool => strlen(rawurldecode($part)) >= self::MIN_SECRET_PART,
        );
        // Clients may mask the user info, so the rest of the URL has to match without it.
        $address = ltrim((string) $uri->withScheme('')->withUserInfo(''), '/');

        $all = [];
        foreach ([$url, (string) $uri, $address, ...$parts, ...$secrets] as $secret) {
            $plain = rawurldecode($secret);
            array_push($all, $secret, $plain, rawurlencode($plain), urlencode($plain));
        }
        $all = array_values(array_unique(array_filter($all, fn (string $secret): bool => $secret !== '')));
        usort($all, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $all;
    }
}
