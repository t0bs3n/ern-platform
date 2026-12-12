<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** R3-05: the site's policy on every page, and a download's own `sandbox` policy that survives it. */
class SecurityHeadersPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_site_policy_is_unchanged_on_pages(): void
    {
        foreach (['/', '/join', '/members/sign-in', '/teaching'] as $address) {
            $this->assertSame(SecurityHeaders::CSP, $this->get($address)->headers->get('Content-Security-Policy'), $address);
        }
    }

    public function test_a_policy_that_starts_with_sandbox_is_kept(): void
    {
        Route::middleware('web')->get('/test-sandboxed-download', fn () => response('x', 200, ['Content-Security-Policy' => "sandbox; default-src 'none'"]));

        $response = $this->get('/test-sandboxed-download');

        $this->assertSame("sandbox; default-src 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
    }

    public function test_any_other_policy_set_by_a_controller_is_replaced_by_the_site_policy(): void
    {
        Route::middleware('web')->get('/test-loose-policy', fn () => response('x', 200, ['Content-Security-Policy' => 'default-src *; script-src *']));
        Route::middleware('web')->get('/test-hidden-sandbox', fn () => response('x', 200, ['Content-Security-Policy' => 'default-src *; sandbox']));
        Route::middleware('web')->get('/test-loose-sandbox', fn () => response('x', 200, ['Content-Security-Policy' => 'sandbox allow-scripts allow-same-origin']));

        $this->assertSame(SecurityHeaders::CSP, $this->get('/test-loose-policy')->headers->get('Content-Security-Policy'));
        $this->assertSame(SecurityHeaders::CSP, $this->get('/test-hidden-sandbox')->headers->get('Content-Security-Policy'));
        $this->assertSame(SecurityHeaders::CSP, $this->get('/test-loose-sandbox')->headers->get('Content-Security-Policy'));
    }

    public function test_a_controller_cannot_set_the_viewer_policy_on_another_route(): void
    {
        Route::middleware('web')->get('/test-viewer-policy', fn () => response('x', 200, ['Content-Security-Policy' => SecurityHeaders::BOOK_VIEWER_CSP]));

        $this->assertSame(SecurityHeaders::CSP, $this->get('/test-viewer-policy')->headers->get('Content-Security-Policy'));
    }
}
