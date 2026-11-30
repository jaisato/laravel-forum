<?php

declare(strict_types=1);

use App\Actions\Forum\DeleteThread;
use App\Actions\Moderation\HidePost;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The addresses the sitemap lists, with their last modification.
 *
 * @return array<string, string|null>
 */
function sitemap(TestCase $test): array
{
    $response = $test->get('/sitemap.xml')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

    $xml = simplexml_load_string((string) $response->getContent());

    expect($xml)->not->toBeFalse();

    $urls = [];

    foreach ($xml->url as $url) {
        $urls[(string) $url->loc] = isset($url->lastmod) ? (string) $url->lastmod : null;
    }

    return $urls;
}

it('lists the home page, the categories and the public threads', function () {
    $category = Category::factory()->create(['slug' => 'laravel']);
    $thread = forumThread(category: $category);

    expect(sitemap($this))->toBe([
        url('/') => null,
        url('/c/laravel') => null,
        url("/t/{$thread->slug}") => $thread->last_posted_at->toAtomString(),
    ]);
});

it('leaves out every thread the public may not see', function () {
    $moderator = User::factory()->moderator()->create();
    $public = forumThread();
    $held = forumThread();
    $hidden = forumThread();
    $deleted = forumThread();
    app(HidePost::class)->handle($held->firstPost, null);
    app(HidePost::class)->handle($hidden->firstPost, $moderator);
    app(DeleteThread::class)->handle($deleted, $moderator);

    $threads = array_values(array_filter(array_keys(sitemap($this)), fn (string $url): bool => str_contains($url, '/t/')));

    expect($threads)->toBe([url("/t/{$public->slug}")]);
});

it('opens with the XML declaration', function () {
    expect($this->get('/sitemap.xml')->assertOk()->getContent())
        ->toStartWith("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">");
});

it('keeps "<?" out of every view, which short_open_tag would read as PHP', function () {
    // Blade compiles only what PHP's tokenizer reads as HTML. With
    // short_open_tag on, PHP's built-in default when there is no php.ini, a
    // "<?" that does not start "<?php" opens PHP code: the sitemap's XML
    // declaration, written in the view even inside {!! !!}, reached PHP
    // uncompiled and /sitemap.xml was a ParseError. CI and the images run
    // PHP with it off, so rendering cannot show it; the views can be read.
    foreach (File::allFiles(resource_path('views')) as $view) {
        expect(preg_match('/<\?(?!php\b)/i', $view->getContents()))
            ->toBe(0, "{$view->getRelativePathname()} holds a \"<?\" that short_open_tag would take for PHP");
    }
});

it('lists the most recently active threads first, up to its limit', function () {
    config(['forum.sitemap.threads' => 2]);
    $old = forumThread();
    $this->travel(1)->minutes();
    $newer = forumThread();
    $this->travel(1)->minutes();
    $newest = forumThread();

    $threads = array_values(array_filter(array_keys(sitemap($this)), fn (string $url): bool => str_contains($url, '/t/')));

    expect($threads)->toBe([url("/t/{$newest->slug}"), url("/t/{$newer->slug}")])
        ->and($threads)->not->toContain(url("/t/{$old->slug}"));
});

it('is rebuilt every hour', function () {
    forumThread();
    sitemap($this);
    $later = forumThread();

    expect(sitemap($this))->not->toHaveKey(url("/t/{$later->slug}"));

    $this->travel(61)->minutes();

    expect(sitemap($this))->toHaveKey(url("/t/{$later->slug}"));
});

it('stops listing a thread the moment it leaves public view, built list or not', function (Closure $retract) {
    $thread = forumThread();
    expect(sitemap($this))->toHaveKey(url("/t/{$thread->slug}"));

    $retract($thread);

    expect(sitemap($this))->not->toHaveKey(url("/t/{$thread->slug}"));
})->with([
    'hidden by a moderator' => [fn ($thread) => app(HidePost::class)->handle($thread->firstPost, User::factory()->moderator()->create())],
    'held by the AI' => [fn ($thread) => app(HidePost::class)->handle($thread->firstPost, null)],
    'deleted by its author' => [fn ($thread) => app(DeleteThread::class)->handle($thread, $thread->author)],
]);

it('never keeps a sitemap that was being built when one of its threads left public view', function () {
    $thread = forumThread();
    $moderator = User::factory()->moderator()->create();
    $hide = true;

    // The thread is hidden, and the sitemap forgotten, while a request is
    // still building it from the threads it has already read.
    DB::listen(function (QueryExecuted $query) use (&$hide, $thread, $moderator): void {
        if ($hide && str_contains($query->sql, 'from "threads"')) {
            $hide = false;
            app(HidePost::class)->handle($thread->firstPost, $moderator);
        }
    });

    expect(sitemap($this))->toHaveKey(url("/t/{$thread->slug}"))
        ->and(sitemap($this))->not->toHaveKey(url("/t/{$thread->slug}"));
});
