<?php
namespace App\Lib\Edition;

use App\Controllers\AppController;

/**
 * Extra pages: the routes, controllers, views and layouts an edition adds (sign-in, billing, the admin area, the
 * marketing pages), and what the core's own pages show of it (the shell's account strip, the start notice). The core's
 * routes are app/Config/routes.yml; an edition's are added to the router while it is hosted (EditionRoutes), and its
 * controllers are found by the name its routes give (ControllerAliases). Self-hosted (NoPages) there are none.
 */
interface Pages
{
    /**
     * The routes the edition adds, as routes.yml writes them: [method (GET, POST, ALL), path, "controller/action[/%1...]"].
     * Admin routes among them answer "not found" to anyone AccountsProvider::isAdmin() refuses (the controllers check).
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public function routes(): array;

    /** The edition's controllers, by the name its routes give them ('account' for "account/signin"). @return array<string, class-string> */
    public function controllers(): array;

    /** The edition's own files under the web root, by their path there (css/hosted.css => its file). @return array<string, string> */
    public function staticFiles(): array;

    /**
     * The edition's look over the core's, for every page of the edition's shell: the style sheets to link and the fonts to
     * preload, each an address under the web root with its version (/css/hosted.css?v=...), and the other origins its pages
     * show images from (https://ujeebu.com: the hosted blog's covers), which the CSP allows for images only.
     * @return array{stylesheets: list<string>, fonts: list<string>, images: list<string>}
     */
    public function look(): array;

    /** The edition's PHP files whose t() calls the translation catalogs cover, besides the core's. Absolute paths, sorted. @return list<string> */
    public function translatedFiles(): array;

    /**
     * The edition's files of copy people read (its views and layouts, its pages' and API's messages, its agent files and
     * their templates, its page scripts), besides the core's: the copy checks read them. Absolute paths, sorted.
     * @return list<string>
     */
    public function copyFiles(): array;

    /** The edition's copy that reaches t() from its configuration, each [text, where it is set]. @return list<array{0: string, 1: string}> */
    public function translatedCopy(): array;

    /**
     * What the edition's shell shows on every page (the layout's $hosted): the account's email and balance, the dashboard
     * link, the form token, whether the balance is used up, the terms and privacy links. Null: the core's shell alone.
     * @return array<string, mixed>|null
     */
    public function shell(): ?array;

    /** The edition's own home page for a visitor of / it does not sign in ($c: the core's home controller), or null for the core's. */
    public function homePage(AppController $c): ?string;

    /** $c's view $view in the edition's signed-out shell with $vars, or null when the core's shell is used. @param array<string, mixed> $vars */
    public function signedOutPage(AppController $c, string $view, array $vars = []): ?string;

    /**
     * What stops a new search now for the signed-in account, else the notice of a start refused for $refused, with its
     * link; null when nothing stops one. @return array{reason: string, text: string, href: string, link: string}|null
     */
    public function startNotice(string $refused): ?array;

    /** The page says the start notice itself (Home, in the New search box): the shell's banner does not repeat it. */
    public function startNoticeShown(): void;

    /** Whether the page said the start notice itself, forgotten for the next page (the layout asks once). */
    public function startNoticeShownOnPage(): bool;

    /** Where a person goes back to after the edition's checkout ($cancelled: its cancel address). */
    public function topupOutcome(bool $cancelled): string;

    /**
     * What a person did on the core's pages, for the edition's admin pages: export {ws, dataset, format, via}, share {ws,
     * dataset}, questions {ws, dataset, answered, guesses}. Ids and counts only, never a request's text, a row or an address;
     * a record that fails never fails what it records. Nothing self-hosted. @param array<string, scalar> $facts
     */
    public function productEvent(string $event, array $facts): void;

    /**
     * $href, a path on this site that a public page links, with where the visit came from when the edition keeps it (a query
     * value, never a cookie); as it is self-hosted.
     */
    public function publicLink(string $href): string;
}
