<?php

declare(strict_types=1);

namespace Wohnpilot\Tests\Http;

use Wohnpilot\Push\PushSender;

/** Subscribing a device to the morning push and the test message. */
final class PushApiTest extends ApiTestCase
{
    private const DEVICE = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => ['p256dh' => 'BKey', 'auth' => 'secret'], 'contentEncoding' => 'aes128gcm'];

    public function testSubscribeTestAndUnsubscribe(): void
    {
        $this->signIn();
        self::assertSame(['publicKey' => 'BPublicTestKey'], self::decode($this->request('GET', '/api/push')));

        self::assertSame(204, $this->request('POST', '/api/push/subscriptions', self::DEVICE)->getStatusCode());
        self::assertSame(204, $this->request('POST', '/api/push/subscriptions', self::DEVICE)->getStatusCode(), 'sending it again is fine');

        self::assertSame(['result' => 'sent'], self::decode($this->request('POST', '/api/push/test', ['endpoint' => self::DEVICE['endpoint']])));
        self::assertSame('wohnpilot-test', $this->push->sent[0]['message']['tag']);

        self::assertSame(204, $this->request('POST', '/api/push/unsubscribe', ['endpoint' => self::DEVICE['endpoint']])->getStatusCode());
        self::assertSame(404, $this->request('POST', '/api/push/test', ['endpoint' => self::DEVICE['endpoint']])->getStatusCode());
    }

    public function testGoneDeviceIsForgotten(): void
    {
        $this->signIn();
        $this->request('POST', '/api/push/subscriptions', self::DEVICE);
        $this->push->outcomes[self::DEVICE['endpoint']] = PushSender::GONE;

        self::assertSame(['result' => 'gone'], self::decode($this->request('POST', '/api/push/test', ['endpoint' => self::DEVICE['endpoint']])));
        self::assertSame(404, $this->request('POST', '/api/push/test', ['endpoint' => self::DEVICE['endpoint']])->getStatusCode());
    }

    public function testRejectsBadSubscriptions(): void
    {
        $this->signIn();
        self::assertSame(422, $this->request('POST', '/api/push/subscriptions', ['endpoint' => 'http://insecure.example'] + self::DEVICE)->getStatusCode());
        self::assertSame(422, $this->request('POST', '/api/push/subscriptions', ['keys' => []] + self::DEVICE)->getStatusCode());
        foreach (['https://push.example/abc', 'https://127.0.0.1/abc', 'https://fcm.googleapis.com@intranet.local/abc', 'https://fcm.googleapis.com.evil.example/abc', 'https://evilfcm.googleapis.com.example/'] as $endpoint) {
            self::assertSame('push_service', self::decode($this->request('POST', '/api/push/subscriptions', ['endpoint' => $endpoint] + self::DEVICE))['error'], "$endpoint is no push service");
        }
        foreach (['https://updates.push.services.mozilla.com/wpush/v2/x', 'https://web.push.apple.com/x', 'https://wns2-db5p.notify.windows.com/w/?token=x'] as $endpoint) {
            self::assertSame(204, $this->request('POST', '/api/push/subscriptions', ['endpoint' => $endpoint] + self::DEVICE)->getStatusCode(), $endpoint);
        }

        $this->session->destroy();
        self::assertSame(401, $this->request('POST', '/api/push/subscriptions', self::DEVICE)->getStatusCode());
    }
}
