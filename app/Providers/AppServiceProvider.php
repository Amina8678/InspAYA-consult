<?php

namespace App\Providers;

use App\Enums\UserStatus;
use App\Http\Controllers\Site\ContactController;
use App\Models\AuditLog;
use App\Models\BlogPost;
use App\Models\Category;
use App\Models\Consultant;
use App\Models\ContactSubmission;
use App\Models\ContactSubmissionNote;
use App\Models\CoreValue;
use App\Models\Faq;
use App\Models\Media;
use App\Models\Page;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Service;
use App\Models\SiteSetting;
use App\Models\Tag;
use App\Models\Testimonial;
use App\Models\User;
use App\Services\Media\Storage\CloudinaryClient;
use App\Services\Media\Storage\CloudinaryStorage;
use App\Services\Media\Storage\LocalPublicStorage;
use App\Services\Media\Storage\MediaStorageManager;
use App\Services\Media\Storage\SdkCloudinaryClient;
use App\Support\SiteSettings;
use App\View\Composers\SiteLayoutComposer;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Once per request (scoped, not singleton, so long-running workers
        // never serve stale settings).
        $this->app->scoped(SiteSettings::class);
        $this->app->scoped(SiteLayoutComposer::class);

        $this->app->singleton(CloudinaryClient::class, fn () => new SdkCloudinaryClient(config('inspaya.media.cloudinary.url')));
        $this->app->singleton(MediaStorageManager::class, fn ($app) => new MediaStorageManager([
            LocalPublicStorage::NAME => fn () => new LocalPublicStorage,
            CloudinaryStorage::NAME => fn () => new CloudinaryStorage(
                $app->make(CloudinaryClient::class),
                (bool) config('inspaya.media.cloudinary.pdfs'),
            ),
        ], (string) config('inspaya.media.disk')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Fail loudly on N+1 queries outside production; views receive plain
        // arrays, so every relation must be eager loaded by the controller.
        Model::preventLazyLoading(! $this->app->isProduction());

        View::composer('public.*', SiteLayoutComposer::class);

        // Password policy for every password set through the app (changes and
        // resets). The SRS defines none beyond hashing (NFR-SEC-01); see
        // docs/admin-auth.md.
        Password::defaults(fn () => Password::min(12)->letters()->mixedCase()->numbers()->symbols());

        // Every permission slug is a Gate ability (e.g. Gate::allows('posts.create'),
        // @can('media.upload'), `permission:` middleware), answered from the
        // permissions tables via the user's role. Unknown slugs are denied.
        // Inactive accounts are denied everything, including policy checks.
        // Other abilities (update, publish, …) fall through to the policies.
        Gate::before(function (User $user, string $ability) {
            if ($user->status !== UserStatus::Active) {
                return false;
            }

            return Permission::isSlug($ability) ? $user->hasPermission($ability) : null;
        });

        // Throttled admin requests (sign-in, password reset) get the admin 429
        // page, with the Retry-After header kept. Public ones keep errors/429.
        $this->app->make(ExceptionHandler::class)->renderable(function (ThrottleRequestsException $e, Request $request) {
            if (! $request->is('admin', 'admin/*') || $request->expectsJson()) {
                return null;
            }

            $retryAfter = $e->getHeaders()['Retry-After'] ?? null;

            return response()->view('admin.errors.429', [
                'retryAfter' => is_numeric($retryAfter) ? (int) $retryAfter : null,
            ], 429, $e->getHeaders());
        });

        // Expired session or CSRF token (419). The contact form is the one
        // public form whose input is worth keeping: send the visitor back to
        // it with their text filled in and a clear note, instead of an error
        // page that discards what they typed. Consent is deliberately not
        // carried over; they must tick it again. Admin screens get a branded
        // page; everything else falls through to errors/419.
        $this->app->make(ExceptionHandler::class)->renderable(function (HttpException $e, Request $request) {
            // Laravel has already turned the TokenMismatchException into a 419 HttpException by now.
            if ($e->getStatusCode() !== 419 || $request->expectsJson()) {
                return null;
            }

            if ($request->routeIs('contact.store')) {
                return redirect()->route('contact')
                    ->withInput($request->except(['_token', 'consent', ContactController::HONEYPOT]))
                    ->withErrors(['session' => 'Your page had been open for a while and expired, so your message was not sent. We have kept what you typed: please tick the box to confirm you have read the privacy notice, then send it again.']);
            }

            if ($request->is('admin', 'admin/*')) {
                return response()->view('admin.errors.419', [], 419);
            }

            return null;
        });

        // Reset emails link to the admin reset page (there is no public one).
        ResetPassword::createUrlUsing(fn (User $user, string $token) => route('admin.password.reset', [
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ]));

        // Contact form (FR-CONT-03 anti-bot, with the honeypot): per IP, a short
        // burst limit and an hourly cap. Exceeding either returns 429.
        RateLimiter::for('contact', fn (Request $request) => [
            Limit::perMinute(3)->by('contact-minute|'.$request->ip()),
            Limit::perHour(10)->by('contact-hour|'.$request->ip()),
        ]);

        // Forgot/reset forms: per email + IP, on top of the broker's own
        // one-link-per-minute throttle.
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(5)
            ->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));

        // Stable aliases for audit_logs.entity_type, so stored rows don't
        // depend on PHP class names.
        Relation::enforceMorphMap([
            'audit_log' => AuditLog::class,
            'blog_post' => BlogPost::class,
            'category' => Category::class,
            'consultant' => Consultant::class,
            'contact_submission' => ContactSubmission::class,
            'contact_submission_note' => ContactSubmissionNote::class,
            'core_value' => CoreValue::class,
            'faq' => Faq::class,
            'media' => Media::class,
            'page' => Page::class,
            'permission' => Permission::class,
            'role' => Role::class,
            'service' => Service::class,
            'site_setting' => SiteSetting::class,
            'tag' => Tag::class,
            'testimonial' => Testimonial::class,
            'user' => User::class,
        ]);
    }
}
