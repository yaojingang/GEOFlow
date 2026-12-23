<?php

namespace Tests\Feature;

use App\Models\DistributionChannel;
use App\Services\GeoFlow\DistributionTargetSitePackageBuilder;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

/**
 * 在真实 PHP 进程里运行下载包中的目标站程序，验证持有渠道密钥的一方也不能写入可执行文件或重放请求。
 */
class DistributionTargetAgentSecurityTest extends TestCase
{
    private const KEY_ID = 'gfk_agent_security';

    private const SECRET = 'gfsec_agent_security_secret';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=';

    private string $extractPath;

    private string $packagePath = '';

    private string $baseUrl;

    private Process $server;

    protected function setUp(): void
    {
        parent::setUp();

        $port = $this->freeTcpPort();
        $this->baseUrl = 'http://127.0.0.1:'.$port;
        $this->extractPath = sys_get_temp_dir().'/geoflow-agent-security-'.bin2hex(random_bytes(6));
        config(['geoflow.outbound_private_targets' => ['127.0.0.1:'.$port]]);

        $channel = new DistributionChannel([
            'name' => 'Agent Security Runtime',
            'domain' => '127.0.0.1',
            'endpoint_url' => $this->baseUrl,
            'channel_type' => DistributionChannel::TYPE_GEOFLOW_AGENT,
            'front_mode' => 'rewrite',
            'status' => DistributionChannel::STATUS_ACTIVE,
        ]);
        $this->packagePath = app(DistributionTargetSitePackageBuilder::class)->build($channel, self::KEY_ID, self::SECRET)['path'];
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->packagePath));
        $this->assertTrue($zip->extractTo($this->extractPath));
        $zip->close();

        $this->server = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', $this->extractPath.'/public'], $this->extractPath);
        $this->server->start();
        $this->waitForServer();
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->server->stop(0);
        }
        if (is_file($this->packagePath)) {
            unlink($this->packagePath);
        }
        File::deleteDirectory($this->extractPath);

        parent::tearDown();
    }

    public function test_uploaded_assets_only_become_files_when_the_content_is_an_image(): void
    {
        $response = $this->publish([
            $this->asset('/storage/a.png', 'shell.php', '<?php echo "executed";'),
            $this->asset('/storage/b.png', 'photo.php', (string) base64_decode(self::PNG)),
            $this->asset('/storage/c.png', 'photo.php.png', (string) base64_decode(self::PNG)),
            $this->asset('/storage/d.svg', 'active.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>'),
            $this->asset('/storage/e.svg', 'logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>'),
            $this->asset('/storage/f.svg', 'exported.svg', '<?xml version="1.0" encoding="utf-8"?><!-- Generator --><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd"><svg xmlns="http://www.w3.org/2000/svg"><g/></svg>'),
            $this->asset('/storage/g.svg', 'entity.svg', '<!DOCTYPE svg [<!ENTITY x "y">]><svg xmlns="http://www.w3.org/2000/svg"><g/></svg>'),
        ]);

        $this->assertSame(200, $response->status(), $response->body());
        $files = array_map('basename', glob($this->extractPath.'/assets/images/*') ?: []);
        sort($files);
        $this->assertSame(['exported.svg', 'logo.svg', 'photo-php.png', 'photo.png'], $files);
    }

    public function test_vector_images_are_accepted_only_when_every_parsed_part_is_passive(): void
    {
        $svg = static fn (string $body, string $attributes = ''): string => '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" '.$attributes.'>'.$body.'</svg>';
        $rejected = [
            'prefixed-script' => $svg('<s:script>1</s:script>', 'xmlns:s="http://www.w3.org/2000/svg"'),
            'xhtml-script' => $svg('<h:script>1</h:script>', 'xmlns:h="http://www.w3.org/1999/xhtml"'),
            'metadata-script' => $svg('<metadata><h:script xmlns:h="http://www.w3.org/1999/xhtml">1</h:script></metadata>'),
            'entity-href' => $svg('<use xlink:href="java&#115;cript:1"/>'),
            'spaced-href' => $svg('<use href="java&#10;script:1"/>'),
            'data-document' => $svg('<image href="data:image/svg+xml;base64,PHN2Zy8+"/>'),
            'link' => $svg('<a href="https://example.test"><rect/></a>'),
            'animated-link' => $svg('<rect><set attributeName="href" to="javascript:1"/></rect>'),
            'event' => $svg('<rect onclick="1"/>'),
            'foreign' => $svg('<foreignObject/>'),
            'stylesheet' => '<?xml version="1.0"?><?xml-stylesheet type="text/xsl" href="https://example.test/x.xsl"?>'.$svg('<g/>'),
            'css-import' => $svg('<style>@import url(https://example.test/x.css);</style>'),
            'broken' => '<svg xmlns="http://www.w3.org/2000/svg"><g></svg>',
        ];
        $accepted = [
            'gradient' => $svg('<defs><linearGradient id="a"><stop offset="0" stop-color="#fff"/></linearGradient></defs><style>.b{fill:url(#a)}</style><path class="b" d="M0 0h1v1z"/>'),
            'reused' => $svg('<defs><path id="a" d="M0 0h1v1z"/></defs><use xlink:href="#a"/>'),
            'embedded' => $svg('<image href="data:image/png;base64,'.self::PNG.'"/>'),
            'editor' => $svg('<i:namedview/><metadata><r:RDF><r:Description r:about=""/></r:RDF></metadata><g i:label="x"/>',
                'xmlns:i="http://www.inkscape.org/namespaces/inkscape" xmlns:r="http://www.w3.org/1999/02/22-rdf-syntax-ns#"'),
        ];
        $images = [];
        foreach ($rejected + $accepted as $name => $content) {
            $images[] = $this->asset('/storage/'.$name.'.svg', $name.'.svg', $content);
        }

        $response = $this->publish($images);

        $this->assertSame(200, $response->status(), $response->body());
        $files = array_map(static fn (string $file): string => basename($file, '.svg'), glob($this->extractPath.'/assets/images/*') ?: []);
        $this->assertEqualsCanonicalizing(array_keys($accepted), $files);
    }

    public function test_a_signed_write_request_is_accepted_only_once(): void
    {
        $body = (string) json_encode(['article' => $this->article()]);
        $headers = $this->signedHeaders('POST', '/geoflow-agent/v1/articles', $body);

        $this->assertSame(200, $this->send($headers, $body)->status());

        $replayed = $this->send($headers, $body);
        $this->assertSame(401, $replayed->status());
        $this->assertSame('nonce_replayed', $replayed->json('error'));

        // 正常重试会重新签名，不受影响。
        $retry = $this->send($this->signedHeaders('POST', '/geoflow-agent/v1/articles', $body), $body);
        $this->assertSame(200, $retry->status());
    }

    public function test_expired_nonces_are_removed_from_the_target_site(): void
    {
        $directory = $this->extractPath.'/storage/nonces';
        $this->assertSame(200, $this->publish([])->status());
        $stale = $directory.'/'.str_repeat('a', 64);
        touch($stale, time() - 7200);

        $this->assertSame(200, $this->publish([])->status());

        $this->assertFileDoesNotExist($stale);
        $this->assertCount(2, glob($directory.'/*') ?: []);
    }

    /** @param list<array<string,string>> $images */
    private function publish(array $images): Response
    {
        $body = (string) json_encode(['article' => $this->article(), 'assets' => ['images' => $images]]);

        return $this->send($this->signedHeaders('POST', '/geoflow-agent/v1/articles', $body), $body);
    }

    /** @param array<string,string> $headers */
    private function send(array $headers, string $body): Response
    {
        return Http::timeout(5)->withHeaders($headers)
            ->withBody($body, 'application/json')
            ->post($this->baseUrl.'/geoflow-agent/v1/articles');
    }

    /** @return array<string,mixed> */
    private function article(): array
    {
        return [
            'id' => 7,
            'slug' => 'agent-security',
            'title' => 'Agent security',
            'content_html' => '<p>正文</p>',
            'created_at' => '2026-09-13T00:00:00+00:00',
        ];
    }

    /** @return array<string,string> */
    private function asset(string $sourceUrl, string $filename, string $content): array
    {
        return ['source_url' => $sourceUrl, 'filename' => $filename, 'content_base64' => base64_encode($content)];
    }

    /** @return array<string,string> */
    private function signedHeaders(string $method, string $path, string $body): array
    {
        $timestamp = now()->toIso8601String();
        $nonce = (string) Str::uuid();
        $bodyHash = hash('sha256', $body);

        return [
            'X-GEOFlow-Key-Id' => self::KEY_ID,
            'X-GEOFlow-Timestamp' => $timestamp,
            'X-GEOFlow-Nonce' => $nonce,
            'X-GEOFlow-Idempotency-Key' => (string) Str::uuid(),
            'X-GEOFlow-Body-SHA256' => $bodyHash,
            'X-GEOFlow-Signature' => hash_hmac('sha256', implode("\n", [$method, $path, $timestamp, $nonce, $bodyHash]), self::SECRET),
            'X-GEOFlow-Event' => 'article.publish',
        ];
    }

    private function freeTcpPort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($server, $errstr);
        $address = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr((string) strrchr($address, ':'), 1);
    }

    private function waitForServer(): void
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            try {
                if (Http::timeout(1)->get($this->baseUrl.'/')->status() < 500) {
                    return;
                }
            } catch (\Throwable) {
                usleep(100000);
            }
        }

        $this->fail('Target site server did not start: '.$this->server->getErrorOutput());
    }
}
