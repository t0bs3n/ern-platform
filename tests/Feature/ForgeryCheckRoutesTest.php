<?php

namespace Tests\Feature;

use App\Database\SavedSearches;
use App\Http\Middleware\PreventRequestForgery;
use App\Models\User;
use App\Search\PublicationQuery;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** R6-07: the forgery check is off on exactly one route (docs/DECISIONS.md section 4), and every other writing route keeps it. */
class ForgeryCheckRoutesTest extends TestCase
{
    use RefreshDatabase;

    private const THE_ONE = 'saved.stop-emails.act';

    public function test_every_writing_route_but_the_stop_link_keeps_the_forgery_check(): void
    {
        // The HTTP kernel puts the middleware groups ("web") into the router when it is made.
        app(Kernel::class);
        // No path list may switch the check off anywhere: the one exception is on the route itself.
        $this->assertSame([], app(PreventRequestForgery::class)->getExcludedPaths());
        $checked = 0;
        $without = [];
        foreach (Route::getRoutes() as $route) {
            if (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) === []) {
                continue;
            }
            $middleware = app('router')->resolveMiddleware($route->gatherMiddleware(), $route->excludedMiddleware());
            if (in_array(PreventRequestForgery::class, $middleware, true)) {
                $checked++;

                continue;
            }
            $without[] = ($route->getName() ?? '(unnamed)').' '.implode('|', $route->methods()).' '.$route->uri();
        }

        $this->assertGreaterThan(50, $checked, 'The route table was not read.');
        $this->assertCount(1, $without, 'Writing routes without the forgery check: '.implode('; ', $without));
        $this->assertStringStartsWith(self::THE_ONE.' ', $without[0]);
        $this->assertStringContainsString('saved/stop-emails/{token}', $without[0]);
    }

    public function test_the_exception_is_a_route_not_a_path_list(): void
    {
        // The GET twin has no writing method; the route that is left is the POST alone.
        app(Kernel::class);
        $route = Route::getRoutes()->getByName(self::THE_ONE);
        $this->assertSame(['POST'], $route->methods());
        $this->assertNotContains(PreventRequestForgery::class, app('router')->resolveMiddleware($route->gatherMiddleware(), $route->excludedMiddleware()));
        // Control: the same lookup finds the check on a route that has it.
        $other = Route::getRoutes()->getByName('saved.searches.store');
        $this->assertContains(PreventRequestForgery::class, app('router')->resolveMiddleware($other->gatherMiddleware(), $other->excludedMiddleware()));
    }

    public function test_other_saved_routes_still_answer_419_without_a_token(): void
    {
        $this->app->instance('env', 'staging');
        $member = User::factory()->create();
        $params = PublicationQuery::fromArray(['q' => 'stress'])->toParams();
        $id = DB::table('saved_searches')->insertGetId([
            'user_id' => $member->id, 'params' => json_encode($params), 'params_hash' => SavedSearches::hash($params),
            'email_frequency' => 'week', 'digest_checked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($member)->post('/saved/searches', ['q' => 'other'])->assertStatus(419);
        $this->actingAs($member)->put('/saved/searches/'.$id.'/emails', ['emails' => 'none'])->assertStatus(419);
        $this->actingAs($member)->delete('/saved/searches/'.$id)->assertStatus(419);

        $this->assertSame(1, DB::table('saved_searches')->count());
        $this->assertSame('week', DB::table('saved_searches')->value('email_frequency'));
    }
}
