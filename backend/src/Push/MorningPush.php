<?php

declare(strict_types=1);

namespace Wohnpilot\Push;

/**
 * The cron job's work (bin/notify.php): the digest of the day to every
 * device that has not had one today. Safe to run twice; devices that are
 * gone are forgotten.
 */
final class MorningPush
{
    public function __construct(
        private readonly PushSubscriptions $subscriptions,
        private readonly PushSender $sender,
        private readonly DailyDigest $digest = new DailyDigest(),
    ) {
    }

    /**
     * @param list<array<string, mixed>> $agenda items of AgendaService::forOverview
     * @param list<string> $members ids of the people in the household; devices of anyone else get nothing
     * @return array{message: ?array, sent: int, gone: int, failed: int, skipped: int, left: int}
     */
    public function run(array $agenda, string $today, array $members): array
    {
        $result = ['message' => $this->digest->build($agenda, $today), 'sent' => 0, 'gone' => 0, 'failed' => 0, 'skipped' => 0, 'left' => 0];
        if ($result['message'] === null) {
            return $result;
        }
        foreach ($this->subscriptions->all() as $subscription) {
            if (!in_array($subscription['person'], $members, true)) {
                // Left the household (perhaps only by an edit in the Notes app): the device stays, in case they come back
                $result['left']++;
                continue;
            }
            if ($subscription['last_sent'] === $today) {
                $result['skipped']++;
                continue;
            }
            $outcome = $this->sender->send($subscription, $result['message']);
            if ($outcome === PushSender::SENT) {
                $this->subscriptions->markSent($subscription['endpoint'], $today);
                $result['sent']++;
            } elseif ($outcome === PushSender::GONE) {
                $this->subscriptions->remove($subscription['endpoint']);
                $result['gone']++;
            } else {
                $result['failed']++;
            }
        }
        return $result;
    }
}
