<?php
namespace App\Lib\Edition\SelfHosted;

use App\Controllers\AppController;
use App\Lib\Edition\Pages;

/** Self-hosted pages: the core's own routes, pages and shell, nothing added. */
final class NoPages implements Pages
{
    public function routes(): array { return []; }
    public function controllers(): array { return []; }
    public function staticFiles(): array { return []; }
    public function look(): array { return ['stylesheets' => [], 'fonts' => [], 'images' => []]; }
    public function translatedFiles(): array { return []; }
    public function copyFiles(): array { return []; }
    public function translatedCopy(): array { return []; }
    public function shell(): ?array { return null; }
    public function homePage(AppController $c): ?string { return null; }
    public function signedOutPage(AppController $c, string $view, array $vars = []): ?string { return null; }
    public function startNotice(string $refused): ?array { return null; }
    public function startNoticeShown(): void {}
    public function startNoticeShownOnPage(): bool { return false; }
    public function topupOutcome(bool $cancelled): string { return ''; }
    public function productEvent(string $event, array $facts): void {}
    public function publicLink(string $href): string { return $href; }
}
