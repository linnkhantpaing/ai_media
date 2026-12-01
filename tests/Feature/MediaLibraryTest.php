<?php

namespace Tests\Feature;

use App\Jobs\ImportYouTubeVideo;
use App\Models\CustomerPackageAssignment;
use App\Models\MediaProject;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\User;
use App\Services\Library\LibraryCatalog;
use App\Services\Library\LibrarySettings;
use App\Support\YouTubeUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** Media Library: browse YouTube and the Internet Archive, save with a to-do status, and send to Studio within the plan. */
class MediaLibraryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Storage::fake('r2');
        config(['filesystems.media_disk' => 'local', 'media.studio_testing' => false]);
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    private function customer(array $overrides = ['workflows' => ['movie' => ['access' => 'locked']]]): User
    {
        $user = User::factory()->create(['managed_account' => true]);
        $package = Package::factory()->create(['status' => 'active', 'published_version' => 1]);
        $def = array_replace($package->definition, $overrides);
        $version = PackageVersion::create(['package_id' => $package->id, 'number' => 1, 'definition' => $def, 'actor_id' => $this->admin->id]);
        CustomerPackageAssignment::create(['user_id' => $user->id, 'package_id' => $package->id, 'package_version_id' => $version->id, 'assigned_by' => $this->admin->id,
            'source' => 'account_creation', 'snapshot' => ['id' => $package->id, 'name' => $package->name, 'code' => $package->code, 'type' => 'paid', 'version' => 1, 'definition' => $def],
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(29), 'allowance_starts_at' => now()->subDay()]);

        return $user;
    }

    private function fakeArchive(string $runtime = '00:02:00'): void
    {
        Http::fake([
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['numFound' => 40, 'docs' => [
                ['identifier' => 'night_of_the_living_dead', 'title' => 'Night of the Living Dead', 'year' => '1968', 'downloads' => 900000, 'runtime' => '1:36:00'],
                ['identifier' => 'his_girl_friday', 'title' => 'His Girl Friday', 'year' => '1940', 'downloads' => 400000, 'runtime' => '1:32:00'],
            ]]]),
            'archive.org/metadata/*' => Http::response(['metadata' => ['title' => 'A short classic', 'year' => '1925', 'runtime' => $runtime, 'description' => 'Public domain film.'], 'item' => ['downloads' => 1200]]),
        ]);
    }

    private function setKey(): void
    {
        app(LibrarySettings::class)->update($this->admin, 0, fn (array $config) => $config, 'key_saved', [], 'AIzaTestKey_0123456789abcdef');
    }

    private function youtubeVideo(string $id, int $views): array
    {
        return ['id' => $id, 'snippet' => ['title' => 'Video '.$id, 'channelTitle' => 'Channel', 'channelId' => 'UC'.str_repeat('a', 22), 'publishedAt' => now()->subDays(2)->toIso8601String(),
            'thumbnails' => ['high' => ['url' => 'https://i.ytimg.com/vi/'.$id.'/hqdefault.jpg']], 'liveBroadcastContent' => 'none'],
            'contentDetails' => ['duration' => 'PT12M30S'], 'statistics' => ['viewCount' => (string) $views, 'likeCount' => '10'], 'status' => ['privacyStatus' => 'public', 'license' => 'youtube']];
    }

    public function test_the_page_renders_for_every_customer_with_the_plan_and_tabs(): void
    {
        $user = $this->customer();
        $this->actingAs($user)->get('/library')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('library/index')
            ->where('youtubeReady', false)->where('tabs', fn ($list) => ! in_array('trending', collect($list)->all(), true))->where('plan.workflows.subtitles.access', 'included')->where('plan.workflows.movie.access', 'locked')
            ->where('savedCounts.all', 0)->has('endpoints.send'));
        $this->get('/library/feed?tab=movies')->assertOk()->assertJsonPath('not_ready', true);
    }

    public function test_free_classics_come_from_the_internet_archive_with_a_hot_row_and_paging(): void
    {
        $this->fakeArchive();
        $user = $this->customer();
        $this->actingAs($user)->getJson('/library/feed?tab=free&decade=1960&genre=Horror')->assertOk()
            ->assertJsonPath('hot.0.id', 'night_of_the_living_dead')->assertJsonPath('hot.0.license', 'public_domain')->assertJsonPath('hot.0.duration', 5760)->assertJsonPath('next', '2');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'advancedsearch') && str_contains(urldecode($request->url()), 'year:[1960 TO 1969]') && str_contains(urldecode($request->url()), 'subject:("Horror")'));
        // Cached: a second visit makes no new request.
        $this->getJson('/library/feed?tab=free&decade=1960&genre=Horror')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_youtube_trending_mixes_countries_and_hidden_videos_never_show(): void
    {
        $this->setKey();
        Http::fake(['www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => [$this->youtubeVideo('aaaaaaaaaaa', 900), $this->youtubeVideo('bbbbbbbbbbb', 500), $this->youtubeVideo('ccccccccccc', 100)]])]);
        $settings = app(LibrarySettings::class);
        $settings->update($this->admin, $settings->current()['revision'], fn (array $config) => [...$config, 'hidden' => [['type' => 'video', 'id' => 'bbbbbbbbbbb', 'title' => 'Hidden']]], 'settings_hidden');
        $user = $this->customer();
        $feed = $this->actingAs($user)->getJson('/library/feed?tab=trending&country=world')->assertOk()->json();
        $ids = array_column([...$feed['hot'], ...$feed['items']], 'id');
        $this->assertSame(['aaaaaaaaaaa', 'ccccccccccc'], $ids);
        $this->assertSame(750, $feed['hot'][0]['duration']);
        $this->assertGreaterThan(1, count(Http::recorded()));
    }

    public function test_a_search_keeps_only_videos_that_mention_what_was_typed(): void
    {
        $this->setKey();
        $match = $this->youtubeVideo('aaaaaaaaaaa', 900);
        $match['snippet']['title'] = 'Avengers Endgame full movie';
        Http::fake([
            'www.googleapis.com/youtube/v3/search*' => Http::response(['items' => [['id' => ['videoId' => 'aaaaaaaaaaa']], ['id' => ['videoId' => 'bbbbbbbbbbb']]], 'nextPageToken' => 'NEXT']),
            'www.googleapis.com/youtube/v3/videos*' => Http::response(['items' => [$match, $this->youtubeVideo('bbbbbbbbbbb', 500)]]),
        ]);
        $user = $this->customer();
        $feed = $this->actingAs($user)->getJson('/library/feed?tab=movies&q='.urlencode('avengrs endgame'))->assertOk()->json();
        $this->assertSame(['aaaaaaaaaaa'], array_column($feed['items'], 'id'));
        $this->assertSame('NEXT', $feed['next']);

        // Gibberish matches nothing, and paging stops instead of spending more quota.
        $feed = $this->actingAs($user)->getJson('/library/feed?tab=movies&q=ssssssssssss')->assertOk()->json();
        $this->assertSame([], $feed['items']);
        $this->assertNull($feed['next']);

        // One customer cannot spend the shared daily quota: new searches stop at the daily cap,
        // while a search already cached still answers.
        Cache::put('library-searches:'.$user->id.':'.now('America/Los_Angeles')->toDateString(), LibraryCatalog::SEARCHES_PER_DAY, now()->addDay());
        $sent = count(Http::recorded());
        $this->getJson('/library/feed?tab=movies&q=brand+new+search')->assertOk()->assertJsonPath('limited', true)->assertJsonPath('items', []);
        $this->assertSame($sent, count(Http::recorded()));
        $this->getJson('/library/feed?tab=movies&q='.urlencode('avengrs endgame'))->assertOk()->assertJsonPath('items.0.id', 'aaaaaaaaaaa');
    }

    public function test_saving_tracks_a_to_do_status_and_note_per_customer(): void
    {
        $user = $this->customer();
        $item = ['source' => 'archive', 'id' => 'his_girl_friday', 'title' => 'His Girl Friday', 'channel' => 'Internet Archive', 'thumbnail' => 'https://archive.org/services/img/his_girl_friday', 'duration' => 5520, 'license' => 'public_domain'];
        $saved = $this->actingAs($user)->postJson('/library/saved', $item)->assertCreated()->assertJsonPath('item.saved.status', 'todo')->assertJsonPath('counts.all', 1)->json('item.saved.id');
        $this->postJson('/library/saved', $item)->assertCreated()->assertJsonPath('counts.all', 1);
        $this->patchJson('/library/saved', ['ids' => [$saved], 'status' => 'progress', 'note' => 'Burmese recap'])->assertOk()->assertJsonPath('counts.progress', 1);
        $this->getJson('/library/feed?tab=saved&status=progress')->assertOk()->assertJsonPath('items.0.saved.note', 'Burmese recap')->assertJsonPath('counts.all', 1);

        $other = $this->customer();
        $this->actingAs($other)->patchJson('/library/saved', ['ids' => [$saved], 'status' => 'done'])->assertOk()->assertJsonPath('counts.all', 0);
        $this->deleteJson('/library/saved', ['ids' => [$saved]])->assertOk();
        $this->assertDatabaseHas('media_library_items', ['id' => $saved, 'status' => 'progress']);
        $this->actingAs($user)->deleteJson('/library/saved', ['ids' => [$saved]])->assertOk()->assertJsonPath('counts.all', 0);
    }

    public function test_send_to_studio_checks_the_plan_and_starts_an_archive_import(): void
    {
        Queue::fake();
        $this->fakeArchive('00:02:00');
        $user = $this->customer();
        DB::table('media_library_items')->insert(['user_id' => $user->id, 'source' => 'archive', 'video_id' => 'short_classic', 'title' => 'A short classic', 'duration' => 120, 'license' => 'public_domain', 'status' => 'todo', 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($user)->postJson('/library/send', ['source' => 'archive', 'id' => 'short_classic', 'workflow' => 'movie'])->assertUnprocessable()->assertJsonValidationErrors('workflow');
        $response = $this->postJson('/library/send', ['source' => 'archive', 'id' => 'short_classic', 'workflow' => 'subtitles'])->assertCreated();
        $project = MediaProject::findOrFail($response->json('project'));
        $this->assertSame('https://archive.org/details/short_classic', $project->source_url);
        $this->assertSame('subtitles', $project->settings['workflow']);
        $this->assertSame('subs', $project->settings['mode']);
        Queue::assertPushed(ImportYouTubeVideo::class, fn ($job) => $job->projectId === $project->id);
        $this->assertDatabaseHas('media_library_items', ['user_id' => $user->id, 'video_id' => 'short_classic', 'status' => 'progress', 'media_project_id' => $project->id]);
        $this->getJson('/library/video/archive/short_classic')->assertOk()->assertJsonPath('video.project', $project->id)->assertJsonPath('video.saved.status', 'progress');
    }

    public function test_send_needs_youtube_import_in_the_plan_and_a_deleted_project_returns_the_video_to_to_do(): void
    {
        Queue::fake();
        $this->fakeArchive('00:02:00');
        $user = $this->customer(['workflows' => ['movie' => ['access' => 'locked']], 'features' => [...Package::factory()->make()->definition['features'], 'youtube' => false]]);
        $this->actingAs($user)->postJson('/library/send', ['source' => 'archive', 'id' => 'short_classic', 'workflow' => 'subtitles'])
            ->assertUnprocessable()->assertJsonValidationErrors('workflow');
        Queue::assertNothingPushed();

        // A saved video whose project was deleted goes back to To do and no longer points at it.
        $owner = $this->customer();
        $project = MediaProject::factory()->create(['user_id' => $owner->id]);
        $id = DB::table('media_library_items')->insertGetId(['user_id' => $owner->id, 'source' => 'archive', 'video_id' => 'gone', 'title' => 'Gone', 'duration' => 60, 'license' => 'public_domain',
            'status' => 'progress', 'media_project_id' => $project->id, 'created_at' => now(), 'updated_at' => now()]);
        $project->delete();
        $feed = $this->actingAs($owner)->getJson('/library/feed?tab=saved')->assertOk()->json();
        $this->assertSame([null, 'todo'], [$feed['items'][0]['project'], $feed['items'][0]['saved']['status']]);
        $this->assertSame(1, $feed['counts']['todo']);
        $this->assertDatabaseHas('media_library_items', ['id' => $id, 'status' => 'todo', 'media_project_id' => null]);
    }

    public function test_send_refuses_videos_longer_than_the_plan_allows_and_customers_without_a_plan(): void
    {
        Queue::fake();
        $this->fakeArchive('00:20:00');
        $this->actingAs($this->customer())->postJson('/library/send', ['source' => 'archive', 'id' => 'long_classic', 'workflow' => 'subtitles'])->assertUnprocessable()->assertJsonValidationErrors('workflow');
        $this->actingAs(User::factory()->create())->postJson('/library/send', ['source' => 'archive', 'id' => 'long_classic', 'workflow' => 'subtitles'])->assertUnprocessable();
        Queue::assertNothingPushed();
        $this->assertSame(0, MediaProject::count());
    }

    public function test_archive_links_are_accepted_wherever_youtube_links_are(): void
    {
        $this->assertSame('https://archive.org/details/charlie_chaplin_film_fest', YouTubeUrl::normalize('https://archive.org/embed/charlie_chaplin_film_fest'));
        $this->assertTrue(YouTubeUrl::isArchive('https://archive.org/details/charlie_chaplin_film_fest'));
        $this->assertSame('jNQXAC9IVRw', YouTubeUrl::id('https://youtu.be/jNQXAC9IVRw'));
        $this->assertNull(YouTubeUrl::normalize('https://example.com/details/x'));
    }

    public function test_admin_manages_the_key_tabs_and_picks_with_revisions(): void
    {
        $this->actingAs($this->admin, 'admin')->get('/admin/settings/media-library')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('admin/media-library')
            ->where('settings.key_set', false)->where('settings.tabs.movies.enabled', true));
        $settings = $this->putJson('/admin/settings/media-library/key', ['revision' => 0, 'key' => 'AIzaTestKey_0123456789abcdef'])->assertOk()->assertJsonPath('settings.key_set', true)->json('settings');
        $this->assertStringEndsWith('cdef', $settings['key_hint']);
        $this->assertStringNotContainsString('AIzaTestKey', (string) DB::table('media_library_settings')->value('youtube_key'));

        $tabs = $settings['tabs'];
        $tabs['football']['enabled'] = false;
        $tabs['movies']['keywords'] = ['thai movie recap'];
        $pick = ['source' => 'archive', 'id' => 'his_girl_friday', 'tab' => 'free', 'label' => 'Classic', 'title' => 'His Girl Friday', 'url' => 'https://archive.org/details/his_girl_friday'];
        $saved = $this->putJson('/admin/settings/media-library', ['revision' => $settings['revision'], 'tabs' => $tabs, 'order' => array_reverse($settings['order']), 'channels' => [], 'picks' => [$pick], 'hidden' => [], 'action' => 'tabs'])
            ->assertOk()->assertJsonPath('settings.tabs.football.enabled', false)->assertJsonPath('settings.picks.0.label', 'Classic')->json('settings');
        $this->putJson('/admin/settings/media-library', ['revision' => $settings['revision'], 'tabs' => $tabs, 'order' => $settings['order'], 'channels' => [], 'picks' => [], 'hidden' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->assertDatabaseHas('audit_events', ['action' => 'library.settings_tabs']);
        $this->assertSame(2, $saved['revision']);
    }

    public function test_admin_tabs_and_picks_reach_customers(): void
    {
        $this->setKey();
        $settings = app(LibrarySettings::class);
        $settings->update($this->admin, $settings->current()['revision'], function (array $config): array {
            $config['tabs']['football']['enabled'] = false;
            $config['picks'] = [['source' => 'archive', 'id' => 'his_girl_friday', 'tab' => 'free', 'label' => 'Classic', 'title' => 'His Girl Friday', 'url' => 'https://archive.org/details/his_girl_friday']];

            return $config;
        }, 'settings_tabs');
        $this->actingAs($this->customer())->get('/library')->assertInertia(fn (AssertableInertia $page) => $page->where('youtubeReady', true)->where('pickTabs.0', 'free')
            ->where('tabs', fn ($list) => ! in_array('football', collect($list)->all(), true) && collect($list)->first() === 'movies'));
        $this->fakeArchive();
        $this->getJson('/library/feed?tab=free')->assertOk()->assertJsonPath('picks.0.id', 'his_girl_friday')->assertJsonPath('picks.0.label', 'Classic');
    }

    public function test_customers_cannot_reach_admin_library_settings(): void
    {
        $this->actingAs($this->customer())->get('/admin/settings/media-library')->assertRedirect();
        $this->actingAs(User::factory()->create(['is_admin' => false]), 'admin')->putJson('/admin/settings/media-library/key', ['revision' => 0, 'key' => 'AIzaTestKey_0123456789abcdef'])->assertForbidden();
    }
}
