<?php

namespace Tests\Unit;

use App\Services\Accurate\AccurateApiTokenClient;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class AccurateClientWriteTest extends TestCase
{
    private const PATH = '/accurate/api/other-payment/save.do';

    private $server;

    protected function setUp(): void
    {
        parent::setUp();

        // Menerima koneksi tapi tidak pernah menjawab, seperti Accurate yang sedang lambat.
        $this->server = stream_socket_server('tcp://127.0.0.1:0');
        config([
            'accurate.host' => 'http://' . stream_socket_get_name($this->server, false),
            'accurate.token' => 'rahasia-token',
            'accurate.signature_key' => 'a1b2c3d4e5f60718',
            'accurate.timeout' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
        }
        parent::tearDown();
    }

    private function receivedRequests(): int
    {
        $count = 0;
        while ($connection = @stream_socket_accept($this->server, 0)) {
            $count++;
            fclose($connection);
        }

        return $count;
    }

    public function test_write_is_sent_only_once_when_accurate_does_not_answer(): void
    {
        $result = (new AccurateApiTokenClient())->request('POST', self::PATH, '{"amount":1}');

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['outcome_unknown']);
        $this->assertSame(1, $this->receivedRequests());
    }

    public function test_write_that_never_reached_accurate_can_be_retried(): void
    {
        fclose($this->server);

        $result = (new AccurateApiTokenClient())->request('POST', self::PATH, '{"amount":1}');

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['outcome_unknown']);
    }

    public function test_log_does_not_contain_token_signature_or_body(): void
    {
        $logged = '';
        Log::listen(function ($event) use (&$logged) {
            $logged .= $event->message . json_encode($event->context);
        });

        (new AccurateApiTokenClient())->request('POST', self::PATH, '{"keterangan":"isi-payload"}');

        $this->assertStringContainsString('Accurate write not confirmed', $logged);
        $this->assertStringNotContainsString('rahasia-token', $logged);
        $this->assertStringNotContainsString('signature', $logged);
        $this->assertStringNotContainsString('isi-payload', $logged);
    }

    public function test_tls_certificate_is_verified_by_default(): void
    {
        $this->assertTrue(config('accurate.verify_ssl'));
    }
}
