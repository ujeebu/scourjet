<?php

namespace App\Controllers;

use App\Lib\Notify\NotificationStore;

/**
 * In-app notifications. The nav bell renders from the feed AppController exposes; sj.js then
 * polls index() for new ones (updating the badge and the panel, and toasting each new one on
 * whatever page is open), posts seen() when the panel opens and read() when one is opened or
 * Mark all as read is pressed. Both states are kept with the notifications, per workspace (per
 * account, hosted), so they hold across devices and reloads (NotificationStore).
 */
class NotificationsController extends AppController
{
    /**
     * GET /notifications: {unseen, unread, items[{id, ts, seen, read, title, body, url, kind, pill, pillClass, resolved}], running}
     * (unseen: the badge; unread: whether Mark all as read is offered; running: the searches
     * planning or running now, for the top bar's count).
     * ?on={datasetId}: that search's page is open and in view (sj.js), so the decision it shows now
     * counts as read. Notifications that asked for a decision made since show as handled.
     */
    public function index(): string
    {
        $this->header('Cache-Control', 'no-store');
        $on = self::id($_GET['on'] ?? null);
        return $this->json($this->notificationFeed($this->resolveWorkspace()->id, $on) + ['running' => $this->runningCount()]);
    }

    /**
     * POST /notifications/seen: upto={id}, the newest notification the panel showed when it was
     * opened: it and every older one are seen (the badge clears). One that came in after stays new.
     */
    public function seen(): string
    {
        $upto = self::id($_POST['upto'] ?? null);
        if ($upto !== '') { (new NotificationStore())->markSeen($this->resolveWorkspace()->id, $upto); }
        http_response_code(204);
        return '';
    }

    /**
     * POST /notifications/read: ids[] marks those read (the one opened, or whose action was
     * taken; ids that are no notification's change nothing); all=1, or no ids at all (pages from
     * before), marks every one read. Read is seen too.
     */
    public function read(): string
    {
        $store = new NotificationStore();
        $sent = is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [];
        if ($sent === [] || !empty($_POST['all'])) {
            $store->markAllRead($this->resolveWorkspace()->id);
        } else {
            $ids = array_values(array_filter(array_map([self::class, 'id'], $sent), static fn(string $id): bool => $id !== ''));
            if ($ids !== []) { $store->markRead($this->resolveWorkspace()->id, $ids); }
        }
        http_response_code(204);
        return '';
    }

    /** A notification's or a dataset's id as sent, '' when it is not one. */
    private static function id(mixed $v): string
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $v) === 1 ? $v : '';
    }
}
