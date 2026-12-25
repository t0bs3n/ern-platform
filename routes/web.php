<?php

use App\Conference\SubmissionLink;
use App\Database\DigestStopLink;
use App\Http\Controllers\AboutController;
use App\Http\Controllers\AboutPhotoController;
use App\Http\Controllers\AbstractClaimController;
use App\Http\Controllers\ActivationController;
use App\Http\Controllers\Admin\AdminAreaController;
use App\Http\Controllers\Admin\AssemblyAdminController;
use App\Http\Controllers\Admin\AssemblyAttendanceController;
use App\Http\Controllers\Admin\AssemblyBoardController;
use App\Http\Controllers\Admin\AssemblyInvitationController;
use App\Http\Controllers\Admin\AssemblyRecordController;
use App\Http\Controllers\Admin\AssemblyVoteController;
use App\Http\Controllers\Admin\ConferenceAbstractController;
use App\Http\Controllers\Admin\ConferenceAbstractDeleteController;
use App\Http\Controllers\Admin\ConferenceAbstractRecordingController;
use App\Http\Controllers\Admin\ConferenceAdminController;
use App\Http\Controllers\Admin\ConferenceBookController;
use App\Http\Controllers\Admin\ConferenceClaimController;
use App\Http\Controllers\Admin\ConferenceProgramController;
use App\Http\Controllers\Admin\ConferenceProgramSessionController;
use App\Http\Controllers\Admin\ConferenceProgramSlotController;
use App\Http\Controllers\Admin\ConferenceSponsorController;
use App\Http\Controllers\Admin\ConferenceSubmissionController;
use App\Http\Controllers\Admin\ContentController;
use App\Http\Controllers\Admin\DatabaseAdminController;
use App\Http\Controllers\Admin\DatabaseDuplicatesController;
use App\Http\Controllers\Admin\DatabasePeopleController;
use App\Http\Controllers\Admin\DatabaseQueueController;
use App\Http\Controllers\Admin\DatabaseReviewController;
use App\Http\Controllers\Admin\EventAdminController;
use App\Http\Controllers\Admin\LectureProposalAdminController;
use App\Http\Controllers\Admin\LectureSeriesAdminController;
use App\Http\Controllers\Admin\LogsController;
use App\Http\Controllers\Admin\ManualProposalController;
use App\Http\Controllers\Admin\MemberMailingController;
use App\Http\Controllers\Admin\MemberMailingSendController;
use App\Http\Controllers\Admin\MembersAdminController;
use App\Http\Controllers\Admin\MyReviewsController;
use App\Http\Controllers\Admin\NewsController;
use App\Http\Controllers\Admin\NoticeAdminController;
use App\Http\Controllers\Admin\PageController;
use App\Http\Controllers\Admin\PressCheckController;
use App\Http\Controllers\Admin\PressFetchController;
use App\Http\Controllers\Admin\PressSourceController;
use App\Http\Controllers\Admin\ProposalContactController;
use App\Http\Controllers\Admin\ProposalDeleteController;
use App\Http\Controllers\Admin\ProposalSlidesController;
use App\Http\Controllers\Admin\ProposalUnitController;
use App\Http\Controllers\Admin\ReadingListAdminController;
use App\Http\Controllers\Admin\SeriesLectureAdminController;
use App\Http\Controllers\Admin\SubmissionAbstractController;
use App\Http\Controllers\Admin\SubmissionContactController;
use App\Http\Controllers\Admin\SubmissionDecisionController;
use App\Http\Controllers\Admin\SubmissionDeleteController;
use App\Http\Controllers\Admin\SubmissionExportController;
use App\Http\Controllers\Admin\SubmissionReviewerController;
use App\Http\Controllers\Admin\SubmissionSendController;
use App\Http\Controllers\Admin\SystemController;
use App\Http\Controllers\Admin\TeachingUnitAbstractController;
use App\Http\Controllers\Admin\TeachingUnitAdminController;
use App\Http\Controllers\Admin\TeachingUnitDeleteController;
use App\Http\Controllers\Admin\TeachingUnitPermissionsController;
use App\Http\Controllers\Admin\TeachingUnitSlidesController;
use App\Http\Controllers\Admin\TeamMemberController;
use App\Http\Controllers\AtlasController;
use App\Http\Controllers\AtlasDataController;
use App\Http\Controllers\AtlasMeController;
use App\Http\Controllers\AtlasPartController;
use App\Http\Controllers\AtlasPeopleController;
use App\Http\Controllers\AtlasReportController;
use App\Http\Controllers\BookPdfController;
use App\Http\Controllers\ConcernController;
use App\Http\Controllers\ConferenceAgendaCalendarController;
use App\Http\Controllers\ConferenceAgendaController;
use App\Http\Controllers\ConferenceController;
use App\Http\Controllers\DatabaseController;
use App\Http\Controllers\DigestStopController;
use App\Http\Controllers\DirectoryController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\JoinController;
use App\Http\Controllers\LectureProposalController;
use App\Http\Controllers\LegalPageController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\MemberAreaController;
use App\Http\Controllers\MemberArticlesController;
use App\Http\Controllers\MemberAssemblyController;
use App\Http\Controllers\MemberBallotController;
use App\Http\Controllers\MemberPressController;
use App\Http\Controllers\MyLecturesController;
use App\Http\Controllers\MyLecturesLinkController;
use App\Http\Controllers\MyLecturesResendController;
use App\Http\Controllers\NewsController as PublicNewsController;
use App\Http\Controllers\NewsImageController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfilePhotoController;
use App\Http\Controllers\PublicationReportController;
use App\Http\Controllers\ReadingListController;
use App\Http\Controllers\SavedController;
use App\Http\Controllers\SavedSearchController;
use App\Http\Controllers\SponsorLogoController;
use App\Http\Controllers\SubmissionLinkController;
use App\Http\Controllers\SubmissionPageController;
use App\Http\Controllers\SubmitController;
use App\Http\Controllers\TeachingController;
use App\Http\Controllers\TeachingMaterialsController;
use App\Http\Controllers\TeachingSeriesController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Middleware\ExpireTwoFactorChallenge;
use App\Http\Middleware\PreventRequestForgery;
use App\Models\News;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\Package;
use App\Teaching\ProposalLink;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\ConfirmablePasswordController;
use Laravel\Fortify\Http\Controllers\NewPasswordController;
use Laravel\Fortify\Http\Controllers\PasswordController;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;

Route::get('/', HomeController::class)->name('home');

// About Us and Get Involved (R1-04).
Route::get('about', [AboutController::class, 'about'])->name('about');
// R8-18: the photo of a linked person on About Us. Public, but only with the member's own switch on.
// No session and no cookie (R1-67): the answer may be kept by shared caches, and a visitor's session cookie must not be in it.
Route::get('about/people/{person}/photo', [AboutPhotoController::class, 'show'])->whereNumber('person')->name('about.person.photo')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);
Route::get('get-involved', [AboutController::class, 'involved'])->name('involved');

// Conferences (R1-06).
Route::get('conferences', [ConferenceController::class, 'index'])->name('conferences.index');
// The Submit tab (R5-03): public on purpose, like the concern form. The send is declared before the catch-all tab route.
Route::get('conferences/{conference}/submit', [SubmitController::class, 'show'])->name('conferences.submit');
Route::post('conferences/{conference}/submit', [SubmitController::class, 'send'])->middleware('throttle:conference-submit')->name('conferences.submit.send');
// The private link of a submission (R5-04): the token is the only key, no sign-in, no role. The page and every action are the same address.
// "Send me my link again" (R5-06): no token, no gate. Declared before the token routes (the word `link` is no token anyway).
Route::get('submissions/link', [SubmissionLinkController::class, 'show'])->name('submissions.link');
Route::post('submissions/link', [SubmissionLinkController::class, 'store'])->middleware('throttle:submission-resend')->name('submissions.link.send');
// R5-16: the same page for a signed-in member, found only through the account's own `user_id`. Never a token.
Route::middleware(['auth', 'can:use-member-area', 'throttle:submission-mine'])->prefix('submissions/mine/{id}')->where(['id' => '[0-9]{1,18}'])->group(function () {
    Route::get('/', [SubmissionPageController::class, 'showMine'])->name('submissions.mine');
    Route::post('/', [SubmissionPageController::class, 'actMine'])->name('submissions.mine.act');
});
Route::get('submissions/{token}', [SubmissionPageController::class, 'show'])
    ->where('token', SubmissionLink::TOKEN_PATTERN)->middleware('throttle:submission-link')->name('submissions.private');
Route::post('submissions/{token}', [SubmissionPageController::class, 'act'])
    ->where('token', SubmissionLink::TOKEN_PATTERN)->middleware('throttle:submission-link')->name('submissions.private.act');
// The logo of a shown sponsor (R4-18): public, no session and no cookie, so that `public` caching is safe.
Route::get('conferences/{slug}/sponsors/{id}/logo', [SponsorLogoController::class, 'show'])->whereNumber('id')->name('conferences.sponsor-logo')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);
// The Book of Abstracts as a file (R4-19): public, no session and no cookie, so that `public` caching is safe and the viewer of
// R4-32 can fetch it from the same address without credentials. Before the tab address below.
Route::get('conferences/{slug}/book.pdf', [BookPdfController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('conferences.book-pdf')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);
Route::get('conferences/{slug}/abstracts/{id}', [ConferenceController::class, 'abstract'])->where('slug', '[a-z0-9-]+')->whereNumber('id')->name('conferences.abstract');
// The personal agenda of a member (R4-14): add and remove a talk. `whereNumber('slot')` keeps the later addresses
// `agenda/move` (R4-15) and `agenda.ics` (R4-16) apart.
Route::middleware(['auth', 'can:use-member-area', 'throttle:conference-agenda'])->group(function () {
    Route::post('conferences/{slug}/agenda/{slot}', [ConferenceAgendaController::class, 'store'])->where('slug', '[a-z0-9-]+')->whereNumber('slot')->name('conferences.agenda.store');
    Route::delete('conferences/{slug}/agenda/{slot}', [ConferenceAgendaController::class, 'destroy'])->where('slug', '[a-z0-9-]+')->whereNumber('slot')->name('conferences.agenda.destroy');
});
// Moving the agenda a visitor kept in the browser into the account (R4-15): its own group, so it does not also count against the 60 a minute.
Route::middleware(['auth', 'can:use-member-area', 'throttle:conference-agenda-move'])->group(function () {
    Route::post('conferences/{slug}/agenda/move', [ConferenceAgendaController::class, 'move'])->where('slug', '[a-z0-9-]+')->name('conferences.agenda.move');
});
// "Add my agenda to my calendar" (R4-16): a file built on request. A member's own agenda by GET; a visitor posts the ids the browser holds
// (CSRF on, nothing stored). Each has its own limit, and neither reads an id of a member from the address or the body.
Route::middleware(['auth', 'can:use-member-area', 'throttle:conference-agenda-ics'])->group(function () {
    Route::get('conferences/{slug}/agenda.ics', [ConferenceAgendaCalendarController::class, 'member'])->where('slug', '[a-z0-9-]+')->name('conferences.agenda.ics');
});
Route::middleware(['throttle:conference-agenda-ics-guest'])->group(function () {
    Route::post('conferences/{slug}/agenda.ics', [ConferenceAgendaCalendarController::class, 'guest'])->where('slug', '[a-z0-9-]+')->name('conferences.agenda.ics.guest');
});
Route::get('conferences/{conference}/{tab?}', [ConferenceController::class, 'show'])->where('tab', '[a-z]+')->name('conferences.show');

// Events and deadlines (R1-08).
Route::get('events', [EventController::class, 'index'])->name('events.index');
Route::get('events.ics', [EventController::class, 'feed'])->name('events.feed')
    ->middleware('throttle:public-feeds')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);
// "Add to calendar" for one entry (R6-13): public, no session and no cookie, like events.ics. 60 a minute per network.
Route::get('events/{entry}.ics', [EventController::class, 'entry'])->where('entry', '[a-z0-9-]{1,120}')->name('events.entry')
    ->middleware('throttle:events-ics')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);

// Podcast and ERN Live (R1-07).
Route::get('podcast', [MediaController::class, 'podcast'])->name('podcast');
Route::get('live', [MediaController::class, 'live'])->name('live');

// Teaching library (R3-06). Fixed addresses under teaching/ must stay above teaching/{slug} (R3-07).
Route::get('teaching', [TeachingController::class, 'index'])->name('teaching.index');
Route::get('teaching/guide', [TeachingController::class, 'guide'])->name('teaching.guide');
// Propose a lecture (R3-14): anyone, with or without an account. The limits are counted in the controller after validation.
Route::get('teaching/propose', [LectureProposalController::class, 'show'])->name('teaching.propose');
Route::post('teaching/propose', [LectureProposalController::class, 'store'])->middleware('throttle:lecture-proposal')->name('teaching.propose.store');

// "My lectures" (R3-15). The speaker's private link has a page (GET) and its actions (POST on the same address, with a
// field "do"), so the token never appears inside the page. The member's own actions work on a number from the account.
Route::get('teaching/my-lectures', [MyLecturesController::class, 'index'])->name('teaching.my-lectures');
Route::middleware(['auth', 'can:use-member-area', 'throttle:my-lectures-member'])->prefix('teaching/my-lectures/proposals/{id}')->group(function () {
    Route::post('withdraw', [MyLecturesController::class, 'withdraw'])->whereNumber('id')->name('teaching.my-lectures.withdraw');
    Route::post('revise', [MyLecturesController::class, 'revise'])->whereNumber('id')->name('teaching.my-lectures.revise');
    Route::post('permissions', [MyLecturesController::class, 'permissions'])->whereNumber('id')->name('teaching.my-lectures.permissions');
    Route::post('slides', [MyLecturesController::class, 'slides'])->whereNumber('id')->name('teaching.my-lectures.slides');
    Route::post('materials', [MyLecturesController::class, 'texts'])->whereNumber('id')->name('teaching.my-lectures.texts');
    Route::post('materials/send', [MyLecturesController::class, 'send'])->whereNumber('id')->name('teaching.my-lectures.send');
});
// "Send me my link again" (R3-16): anyone, no GET. The limits are counted before the address is read or looked up.
Route::post('teaching/my-lectures/link', [MyLecturesResendController::class, 'store'])
    ->middleware('throttle:my-lectures-resend')->name('teaching.my-lectures.link');
Route::get('teaching/my-lectures/{token}', [MyLecturesLinkController::class, 'show'])
    ->where('token', ProposalLink::TOKEN_PATTERN)->middleware('throttle:my-lectures-link')->name('teaching.my-lectures.private');
Route::post('teaching/my-lectures/{token}', [MyLecturesLinkController::class, 'act'])
    ->where('token', ProposalLink::TOKEN_PATTERN)->middleware('throttle:my-lectures-link')->name('teaching.my-lectures.private.act');
// The permanent page of one lecture of the autumn series (R3-12). No leading zero, so there is one address per lecture.
Route::get('teaching/series/{year}/{n}', [TeachingSeriesController::class, 'lecture'])
    ->where(['year' => '20[0-9]{2}', 'n' => '[1-9][0-9]?'])->name('teaching.series.lecture');
// The calendar file of one lecture (R3-13): public, no session and no cookie, like events.ics.
Route::get('teaching/series/{year}/{n}.ics', [TeachingSeriesController::class, 'calendar'])
    ->where(['year' => '20[0-9]{2}', 'n' => '[1-9][0-9]?'])->name('teaching.series.calendar')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);
$unitSlug = '(?!(?:'.implode('|', array_map(fn (string $w): string => preg_quote($w, '/'), TeachingUnit::RESERVED_SLUGS)).')(?![a-z0-9-]))[a-z0-9-]{1,90}';
Route::get('teaching/{slug}', [TeachingController::class, 'show'])->name('teaching.show')->where('slug', $unitSlug);
Route::get('teaching/{slug}/teacher-guide', [TeachingController::class, 'teacherGuide'])->name('teaching.teacher')->where('slug', $unitSlug);
// The files and the zip of the teaching package (R3-09): public, no session and no cookie, like events.ics. The rights
// are checked on every request. The file names are a fixed list (App\Teaching\Package::FILE_PATTERN).
Route::get('teaching/{slug}/files/{file}', [TeachingMaterialsController::class, 'file'])->name('teaching.file')
    ->where(['slug' => $unitSlug, 'file' => Package::FILE_PATTERN])->middleware('throttle:teaching-files')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);
Route::get('teaching/{slug}/package.zip', [TeachingMaterialsController::class, 'package'])->name('teaching.package')
    ->where('slug', $unitSlug)->middleware('throttle:teaching-package')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);

// Code of Conduct, Imprint and Privacy Policy (R1-05).
Route::get('code-of-conduct', [LegalPageController::class, 'conduct'])->name('conduct');
Route::get('imprint', [LegalPageController::class, 'imprint'])->name('imprint');
Route::get('privacy', [LegalPageController::class, 'privacy'])->name('privacy');

// Become a member (R1-09).
// The concern form (R1-17): public on purpose, like /join. No sign-in, no role; CSRF stays on.
Route::get('report-a-concern', [ConcernController::class, 'show'])->name('concern');
Route::post('report-a-concern', [ConcernController::class, 'send'])->middleware('throttle:concern')->name('concern.send');
Route::get('join', [JoinController::class, 'show'])->name('join');
Route::post('join', [JoinController::class, 'store'])->middleware('throttle:join')->name('join.store');

// News (R1-03).
Route::get('news', [PublicNewsController::class, 'index'])->name('news.index');
Route::get('news/{slug}', [PublicNewsController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('news.show');
Route::get('feed/news.xml', [PublicNewsController::class, 'feed'])->name('feed.news')
    ->middleware('throttle:public-feeds')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);

// News images live in private storage (docs/DECISIONS.md); the controller checks who may see them.
Route::get('news/{news:slug}/image', NewsImageController::class)->name('news.image');

// Sign-in, sign-out and password reset (Fortify's controllers, our addresses).
// Reserved under /members: sign-in, sign-out, forgot-password, reset-password, confirm-password,
// two-factor, two-factor-challenge.
Route::prefix('members')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('sign-in', [AuthenticatedSessionController::class, 'create'])->name('login');
        Route::post('sign-in', [AuthenticatedSessionController::class, 'store'])->name('login.store');
        Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
        Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])->middleware('throttle:password-reset')->name('password.email');
        Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
        Route::post('reset-password', [NewPasswordController::class, 'store'])->middleware('throttle:password-reset-save')->name('password.update');
    });

    // The link in the welcome e-mail (R1-10, R1-11). The controller checks the signature itself,
    // so that an expired, used or broken link gets a friendly page.
    Route::middleware(['guest', 'throttle:activation'])->whereNumber('user')->group(function () {
        Route::get('activate/{user}', [ActivationController::class, 'show'])->name('members.activate');
        Route::post('activate/{user}', [ActivationController::class, 'store'])->name('members.activate.store');
        Route::post('activate/{user}/new-link', [ActivationController::class, 'resend'])->name('members.activate.resend');
    });

    Route::post('sign-out', [AuthenticatedSessionController::class, 'destroy'])->middleware('auth')->name('logout');

    // The fresh password check (R1-28): Fortify's controller, our address. Signed-in only.
    Route::middleware('auth')->group(function () {
        Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])->name('password.confirm');
        Route::post('confirm-password', [ConfirmablePasswordController::class, 'store'])
            ->middleware('throttle:password-confirm')->name('password.confirm.store');
    });

    // Two-factor sign-in (R1-29): the code at sign-in (guests who typed the right password) ...
    Route::middleware(['guest', ExpireTwoFactorChallenge::class])->group(function () {
        Route::get('two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'create'])->name('two-factor.login');
        Route::post('two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'store'])
            ->middleware('throttle:two-factor')->name('two-factor.login.store');
    });

    // ... and setting it up, for every signed-in member. Only 'auth': an admin must always reach these.
    // Switching off and new recovery codes need the fresh password check (R1-28), as the last middleware.
    Route::middleware('auth')->prefix('two-factor')->name('two-factor.')->group(function () {
        Route::get('/', [TwoFactorController::class, 'show'])->name('show');
        Route::post('/', [TwoFactorController::class, 'enable'])->name('enable');
        Route::post('confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:two-factor-setup')->name('confirm');
        Route::get('recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('recovery-codes');
        Route::post('recovery-codes', [TwoFactorController::class, 'regenerate'])->middleware('password.confirm')->name('regenerate-recovery-codes');
        Route::delete('/', [TwoFactorController::class, 'disable'])->middleware('password.confirm')->name('disable');
    });

    Route::get('/', [MemberAreaController::class, 'index'])->middleware(['auth', 'can:use-member-area'])->name('members');

    // New articles (R6-01). Before the researcher route: `articles` and `press` are reserved slugs.
    Route::get('articles', [MemberArticlesController::class, 'index'])->middleware(['auth', 'can:use-member-area'])->name('members.articles');
    Route::get('press', [MemberPressController::class, 'index'])->middleware(['auth', 'can:use-member-area'])->name('members.press');

    // The member's own profile (R1-12): never another member's id in these addresses.
    Route::middleware(['auth', 'can:use-member-area'])->prefix('profile')->name('members.profile')->group(function () {
        Route::delete('atlas', [AtlasMeController::class, 'destroy'])->name('.atlas.destroy');
        Route::get('/', [ProfileController::class, 'show']);
        Route::put('/', [ProfileController::class, 'update'])->name('.update');
        Route::post('email', [ProfileController::class, 'requestEmailChange'])->middleware('throttle:5,60,email-change')->name('.email');
        Route::get('email/confirm/{user}/{hash}', [ProfileController::class, 'confirmEmailChange'])->whereNumber('user')->name('.email.confirm');
        // Change password (R1-30): Fortify's own controller and our action. Never a member id in the address.
        Route::put('password', [PasswordController::class, 'update'])->middleware('throttle:password-change')->name('.password');
        // Sign out my other sessions (R1-30): the framework's logoutOtherDevices.
        Route::post('other-sessions', [ProfileController::class, 'signOutOtherSessions'])->middleware('throttle:other-sessions')->name('.other-sessions');
        Route::post('end-membership', [ProfileController::class, 'requestEnd'])->middleware('throttle:3,1440,end-membership')->name('.end');
        Route::get('data', [ProfileController::class, 'download'])->middleware('throttle:10,1,data-download')->name('.data');
        // The profile photo (R8-17): the member's own photo only, never a member id in these addresses.
        Route::get('photo', [ProfilePhotoController::class, 'own'])->name('.photo');
        Route::post('photo', [ProfilePhotoController::class, 'store'])->middleware('throttle:profile-photo')->name('.photo.store');
        Route::delete('photo', [ProfilePhotoController::class, 'destroy'])->name('.photo.destroy');
        // A member claims an abstract as its author and takes the claim back (R4-35): the member's own claims only, never a member id.
        Route::post('abstract-claims', [AbstractClaimController::class, 'store'])->middleware('throttle:abstract-claim')->name('.abstract-claims.store');
        Route::delete('abstract-claims/{claim}', [AbstractClaimController::class, 'destroy'])->whereNumber('claim')->name('.abstract-claims.destroy');
    });

    // The General Assemblies (R8-09). Before the researcher route: `assemblies` is a reserved slug. The controller looks the
    // assembly up itself (draft, canceled and unknown all answer 404, after the gate).
    Route::middleware(['auth', 'can:use-member-area'])->prefix('assemblies')->name('members.assemblies')->group(function () {
        Route::get('/', [MemberAssemblyController::class, 'index']);
        Route::get('{assembly}', [MemberAssemblyController::class, 'show'])->whereNumber('assembly')->name('.show');
        // The signed minutes of an ended assembly (R8-15): an attachment, members and admins alike.
        Route::get('{assembly}/minutes.pdf', [MemberAssemblyController::class, 'minutes'])->whereNumber('assembly')->name('.minutes');
        Route::get('{assembly}/state', [MemberAssemblyController::class, 'state'])->whereNumber('assembly')
            ->middleware('throttle:assembly-state')->name('.state');
        // Attendance (R8-10): the member checks in or leaves. The forms carry no member id.
        Route::post('{assembly}/present', [MemberAssemblyController::class, 'present'])->whereNumber('assembly')
            ->middleware('throttle:assembly-presence')->name('.present');
        Route::post('{assembly}/leave', [MemberAssemblyController::class, 'leave'])->whereNumber('assembly')
            ->middleware('throttle:assembly-presence')->name('.leave');
        // Casting a ballot (R8-13): the choice is in the POST body only. The form carries no member id.
        Route::post('{assembly}/votes/{vote}/ballot', [MemberBallotController::class, 'cast'])->whereNumber(['assembly', 'vote'])
            ->middleware('throttle:assembly-ballot')->name('.ballot');
    });

    // The member directory and researcher pages (R1-13). Last in this group, so the fixed addresses above win.
    $memberSlug = '(?!(?:'.implode('|', User::RESERVED_SLUGS).')(?![a-z0-9-]))[a-z0-9-]+';
    Route::middleware(['auth', 'can:use-member-area'])->group(function () use ($memberSlug) {
        Route::get('directory', [DirectoryController::class, 'index'])->middleware('throttle:member-directory')->name('members.directory');
        // The photo of a listed member (R8-17).
        Route::get('directory/{slug}/photo', [ProfilePhotoController::class, 'directory'])->where('slug', $memberSlug)->name('members.directory.photo');
        Route::get('{slug}', [DirectoryController::class, 'show'])->where('slug', $memberSlug)
            ->middleware('throttle:member-directory')->name('members.show');
        Route::post('{slug}/contact', [DirectoryController::class, 'contact'])->where('slug', $memberSlug)
            ->middleware('throttle:member-contact')->name('members.contact');
    });
});

// The research database (release 2).
Route::get('database', [DatabaseController::class, 'index'])->middleware('throttle:database-search')->name('database.index');
// Its feed (R2-13): public, no session, no cookie.
Route::get('feed/database.xml', [DatabaseController::class, 'feed'])->name('feed.database')
    ->middleware('throttle:public-feeds')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);
// The saved library (R2-10). The page answers everyone; saving and removing need a member.
Route::get('saved', [SavedController::class, 'index'])->name('saved');
Route::middleware(['auth', 'can:use-member-area', 'throttle:60,1,saved-library'])->group(function () {
    Route::post('saved/publications/{slug}', [SavedController::class, 'store'])->where('slug', '[a-z0-9-]+')->name('saved.store');
    Route::post('saved/move', [SavedController::class, 'move'])->name('saved.move');
    Route::delete('saved/publications/{slug}', [SavedController::class, 'destroy'])->where('slug', '[a-z0-9-]+')->name('saved.destroy');
    Route::post('saved/searches', [SavedSearchController::class, 'store'])->name('saved.searches.store');
    Route::delete('saved/searches/{search}', [SavedSearchController::class, 'destroy'])->whereNumber('search')->name('saved.searches.destroy');
    Route::put('saved/searches/{search}/emails', [SavedSearchController::class, 'emails'])->whereNumber('search')->name('saved.searches.emails');
});

// The one-click stop link of the saved-search e-mail (R6-07). The token is the only key: no gate, no policy, no session, no cookie and no
// forgery check, so that a mail program's one-click POST (RFC 8058) works. This is the one writing route of the site without the check
// (docs/DECISIONS.md section 4); a test fails if any other one loses it. All it can do is switch e-mails off.
Route::get('saved/stop-emails/{token}', [DigestStopController::class, 'show'])->where('token', DigestStopLink::TOKEN_PATTERN)
    ->middleware('throttle:saved-stop')->name('saved.stop-emails')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);
Route::post('saved/stop-emails/{token}', [DigestStopController::class, 'stop'])->where('token', DigestStopLink::TOKEN_PATTERN)
    ->middleware('throttle:saved-stop')->name('saved.stop-emails.act')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);
// The reading lists come before the entries, so that "lists" never counts as an entry (R2-07).
Route::get('database/lists', [ReadingListController::class, 'index'])->name('database.lists');
Route::get('database/lists/{slug}', [ReadingListController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('database.list');
Route::post('database/{slug}/report', [PublicationReportController::class, 'store'])->where('slug', '[a-z0-9-]+')
    ->middleware('throttle:publication-report')->name('database.report');
Route::get('database/{slug}', [DatabaseController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('database.show');

// The atlas (R9-18): public, readable without scripts.
Route::get('atlas', [AtlasController::class, 'index'])->name('atlas');
// The same as plain pages (R9-22), for people and search engines that read without the drawings.
Route::get('atlas/topics/{key}', [AtlasPartController::class, 'topic'])->where('key', '[a-z0-9-]+')->name('atlas.topic');
Route::get('atlas/themes/{key}', [AtlasPartController::class, 'theme'])->where('key', '[a-z0-9-]+')->name('atlas.theme');
Route::get('atlas/countries/{code}', [AtlasPartController::class, 'country'])->where('code', '[a-z]{2}')->name('atlas.country');
// People (R9-23): noindex on every answer (SecurityHeaders), no address in the session (StartSessionWithoutPrivateLinks).
Route::get('atlas/people', [AtlasPeopleController::class, 'index'])->name('atlas.people');
Route::get('atlas/people/{slug}', [AtlasPeopleController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('atlas.person');
// "This is me" (R9-25), for members only. A guest is sent to the sign-in before anything is looked up.
Route::middleware(['auth', 'can:use-member-area'])->prefix('atlas/people/{slug}/this-is-me')->where(['slug' => '[a-z0-9-]+'])->group(function () {
    Route::get('/', [AtlasMeController::class, 'show'])->name('atlas.person.me');
    Route::post('/', [AtlasMeController::class, 'store'])->middleware('throttle:10,60,atlas-link')->name('atlas.person.me.store');
});
// "Report a problem" and "I do not want to be listed" (R9-24): anybody, nothing about the sender is stored. One count with the form of the Database.
Route::get('atlas/report', [AtlasReportController::class, 'show'])->name('atlas.report');
Route::post('atlas/report', [AtlasReportController::class, 'send'])->middleware('throttle:publication-report')->name('atlas.report.send');
Route::get('atlas/gaps', [AtlasPartController::class, 'gaps'])->name('atlas.gaps');
// The generated files of the atlas (R9-17): public, no session and no cookie. Only an open build answers (App\Atlas\BuildStatus).
Route::get('atlas/data/{build}/{file}', [AtlasDataController::class, 'show'])
    ->where(['build' => '[0-9]{1,3}-[A-Za-z0-9]{24}', 'file' => '[a-z]+\.json'])->name('atlas.data')
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);

// The scheduler by web address (R0-11), only for a cron that cannot run commands. Answers 404
// unless ERN_SCHEDULE_TOKEN is set to a long secret and the address carries it (docs/DEPLOY.md).
Route::get('system/run-schedule/{token}', [SystemController::class, 'runSchedule'])
    ->middleware('throttle:run-schedule')->name('system.run-schedule')
    // A call every minute must not leave a session or cookie behind.
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, AddQueuedCookiesToResponse::class, EncryptCookies::class, PreventRequestForgery::class]);

// The admin area: signed in and a role beyond member (the `admin` group); each tab checks its own gates.
Route::prefix('admin')->middleware('admin')->group(function () {
    Route::get('/', [AdminAreaController::class, 'overview'])->name('admin');

    // Members tab (R1-10): applications, for those who manage members (admin).
    // Role changes and the export also need the fresh password check (R1-28), always after the gate.
    Route::middleware('can:manage-members')->group(function () {
        Route::get('members', [MembersAdminController::class, 'index'])->name('admin.members.index');
        Route::post('members/applications/{application}/approve', [MembersAdminController::class, 'approve'])->name('admin.members.applications.approve');
        Route::post('members/applications/{application}/decline', [MembersAdminController::class, 'decline'])->name('admin.members.applications.decline');
        // Somebody else typed the address (R1-72): deleted at once, no e-mail.
        Route::delete('members/applications/{application}', [MembersAdminController::class, 'destroyApplication'])->middleware('password.confirm')->name('admin.members.applications.destroy');
        // Member list and rights editor (R1-15). Only admins change roles.
        Route::post('members/export', [MembersAdminController::class, 'export'])->middleware('password.confirm')->name('admin.members.export');
        // "Invite in writing" (R8-04): the members who excluded e-mail for assembly invitations.
        Route::get('members/by-post', [MembersAdminController::class, 'byPost'])->name('admin.members.by-post');
        // E-mails to all members (R8-05): write, preview and test. Admins only, no fresh password check
        // (the release asks it only for sending, R8-06). Before `members/{member}`; `{mailing}` is a number.
        Route::get('members/mailings', [MemberMailingController::class, 'index'])->name('admin.members.mailings.index');
        Route::get('members/mailings/new', [MemberMailingController::class, 'create'])->name('admin.members.mailings.create');
        Route::post('members/mailings', [MemberMailingController::class, 'store'])->name('admin.members.mailings.store');
        Route::get('members/mailings/{mailing}', [MemberMailingController::class, 'edit'])->whereNumber('mailing')->name('admin.members.mailings.edit');
        Route::put('members/mailings/{mailing}', [MemberMailingController::class, 'update'])->whereNumber('mailing')->name('admin.members.mailings.update');
        Route::delete('members/mailings/{mailing}', [MemberMailingController::class, 'destroy'])->whereNumber('mailing')->name('admin.members.mailings.destroy');
        Route::post('members/mailings/{mailing}/test', [MemberMailingController::class, 'test'])->whereNumber('mailing')
            ->middleware('throttle:mailing-test')->name('admin.members.mailings.test');
        // Sending to all members and stopping it (R8-06). The gate comes before the password check.
        Route::get('members/mailings/{mailing}/send', [MemberMailingSendController::class, 'confirm'])->whereNumber('mailing')
            ->middleware('password.confirm')->name('admin.members.mailings.send');
        Route::post('members/mailings/{mailing}/send', [MemberMailingSendController::class, 'send'])->whereNumber('mailing')
            ->middleware('password.confirm')->name('admin.members.mailings.send.store');
        Route::post('members/mailings/{mailing}/cancel', [MemberMailingSendController::class, 'cancel'])->whereNumber('mailing')
            ->middleware('password.confirm')->name('admin.members.mailings.cancel');
        Route::get('members/{member}', [MembersAdminController::class, 'show'])->whereNumber('member')->name('admin.members.show');
        // The kind of membership (R8-01). The gate comes before the password check.
        Route::put('members/{member}/kind', [MembersAdminController::class, 'updateKind'])->whereNumber('member')
            ->middleware('password.confirm')->name('admin.members.kind');
        // Assembly invitations by post (R8-04). The gate comes before the password check.
        Route::put('members/{member}/by-post', [MembersAdminController::class, 'updateByPost'])->whereNumber('member')
            ->middleware('password.confirm')->name('admin.members.by-post.update');
        Route::put('members/{member}/roles', [MembersAdminController::class, 'updateRoles'])->whereNumber('member')
            ->middleware(['can:administer', 'password.confirm'])->name('admin.members.roles');
        // Remove a member's two-factor sign-in (R1-29): for a member who lost the phone and the recovery codes.
        Route::delete('members/{member}/two-factor', [MembersAdminController::class, 'removeTwoFactor'])->whereNumber('member')
            ->middleware(['can:administer', 'password.confirm'])->name('admin.members.two-factor.destroy');
        // End a membership (R1-31): the page and the action. The gate comes before the password check.
        Route::get('members/{member}/end', [MembersAdminController::class, 'confirmEnd'])->whereNumber('member')
            ->middleware(['can:administer', 'password.confirm'])->name('admin.members.end');
        Route::post('members/{member}/end', [MembersAdminController::class, 'end'])->whereNumber('member')
            ->middleware(['can:administer', 'password.confirm'])->name('admin.members.end.store');
        // Remove a wrong link to a person in the atlas (R9-35).
        Route::delete('members/{member}/atlas', [MembersAdminController::class, 'removeAtlasLink'])->whereNumber('member')
            ->middleware('can:administer')->name('admin.members.atlas.destroy');
        // "Mark as handled": a request to end the membership is closed, the membership continues.
        Route::delete('members/{member}/end-request', [MembersAdminController::class, 'closeEndRequest'])->whereNumber('member')
            ->name('admin.members.end-request.destroy');
    });

    // The reviewer's pages (R5-09): "My reviews" and the review form. Declared before the `manage-conference` group, whose
    // `conference/{conference}` would otherwise answer "reviews" first (and `reviews` is a reserved short name). The gate is
    // `review-submissions`; the policy `review` lets only the row's own reviewer in and answers 404 for every other row, admins included.
    Route::middleware('can:review-submissions')->prefix('conference/reviews')->name('admin.conference.reviews.')->group(function () {
        Route::get('/', [MyReviewsController::class, 'index'])->name('index');
        Route::middleware('can:review,review')->group(function () {
            Route::get('{review}', [MyReviewsController::class, 'show'])->whereNumber('review')->name('show');
            Route::put('{review}', [MyReviewsController::class, 'update'])->whereNumber('review')->name('update');
            Route::get('{review}/conflict', [MyReviewsController::class, 'conflict'])->whereNumber('review')->name('conflict');
            Route::post('{review}/conflict', [MyReviewsController::class, 'confirmConflict'])->whereNumber('review')->name('conflict.store');
        });
    });

    // Conference tab (R1-06): the list for the tab's roles, editing for the conference team.
    Route::get('conference', [ConferenceAdminController::class, 'index'])->name('admin.conference.index');
    Route::middleware('can:manage-conference')->group(function () {
        // New conference (R4-01). "new" is a reserved short name, so it never meets a conference address.
        Route::get('conference/new', [ConferenceAdminController::class, 'create'])->name('admin.conference.create');
        Route::post('conference', [ConferenceAdminController::class, 'store'])->name('admin.conference.store');
        Route::post('conference/{conference}/publish', [ConferenceAdminController::class, 'publish'])->name('admin.conference.publish');
        Route::get('conference/{conference}', [ConferenceAdminController::class, 'edit'])->name('admin.conference.edit');
        Route::put('conference/{conference}', [ConferenceAdminController::class, 'update'])->name('admin.conference.update');

        // The Book of Abstracts file of a conference (R4-19): the page, upload or replace (with the page count), and removal.
        Route::get('conference/{conference}/book', [ConferenceBookController::class, 'edit'])->name('admin.conference.book.edit');
        Route::post('conference/{conference}/book', [ConferenceBookController::class, 'store'])->name('admin.conference.book.store');
        Route::delete('conference/{conference}/book', [ConferenceBookController::class, 'destroy'])->name('admin.conference.book.destroy');

        // The author claims of a conference (R4-35): members say which author of an abstract they are; the team confirms or refuses by hand.
        // A claim of another conference answers 404. Fixed words come before the number.
        Route::prefix('conference/{conference}/claims')->name('admin.conference.claims.')->group(function () {
            Route::get('/', [ConferenceClaimController::class, 'index'])->name('index');
            Route::post('{claim}/confirm', [ConferenceClaimController::class, 'confirm'])->whereNumber('claim')->name('confirm');
            Route::post('{claim}/refuse', [ConferenceClaimController::class, 'refuse'])->whereNumber('claim')->name('refuse');
        });

        // The sponsors of a conference (R4-18). A sponsor of another conference answers 404 (scoped bindings).
        Route::prefix('conference/{conference}/sponsors')->name('admin.conference.sponsors.')->scopeBindings()->group(function () {
            Route::get('/', [ConferenceSponsorController::class, 'index'])->name('index');
            Route::get('new', [ConferenceSponsorController::class, 'create'])->name('create');
            Route::post('/', [ConferenceSponsorController::class, 'store'])->name('store');
            Route::get('{sponsor}', [ConferenceSponsorController::class, 'edit'])->whereNumber('sponsor')->name('edit');
            Route::put('{sponsor}', [ConferenceSponsorController::class, 'update'])->whereNumber('sponsor')->name('update');
            Route::delete('{sponsor}/logo', [ConferenceSponsorController::class, 'removeLogo'])->whereNumber('sponsor')->name('logo.destroy');
            Route::get('{sponsor}/delete', [ConferenceSponsorController::class, 'confirmDelete'])->whereNumber('sponsor')->name('delete');
            Route::delete('{sponsor}', [ConferenceSponsorController::class, 'destroy'])->whereNumber('sponsor')->name('destroy');
        });

        // The program editor (R4-11): rooms and sessions. A room or session of another conference answers 404.
        Route::prefix('conference/{conference}/program')->name('admin.conference.program.')->scopeBindings()->group(function () {
            Route::get('/', [ConferenceProgramController::class, 'index'])->name('index');
            Route::post('rooms', [ConferenceProgramController::class, 'storeRoom'])->name('rooms.store');
            Route::put('rooms/{room}', [ConferenceProgramController::class, 'updateRoom'])->whereNumber('room')->name('rooms.update');
            Route::delete('rooms/{room}', [ConferenceProgramController::class, 'destroyRoom'])->whereNumber('room')->name('rooms.destroy');
            Route::get('sessions/new', [ConferenceProgramSessionController::class, 'create'])->name('sessions.create');
            Route::post('sessions', [ConferenceProgramSessionController::class, 'store'])->name('sessions.store');
            Route::get('sessions/{session}', [ConferenceProgramSessionController::class, 'edit'])->whereNumber('session')->name('sessions.edit');
            Route::put('sessions/{session}', [ConferenceProgramSessionController::class, 'update'])->whereNumber('session')->name('sessions.update');
            Route::get('sessions/{session}/delete', [ConferenceProgramSessionController::class, 'confirmDelete'])->whereNumber('session')->name('sessions.delete');
            Route::delete('sessions/{session}', [ConferenceProgramSessionController::class, 'destroy'])->whereNumber('session')->name('sessions.destroy');
            // Talks and items of a session, and publishing (R4-12). A slot of another session answers 404.
            Route::get('sessions/{session}/talks', [ConferenceProgramSlotController::class, 'index'])->whereNumber('session')->name('talks.index');
            Route::post('sessions/{session}/talks', [ConferenceProgramSlotController::class, 'storeTalk'])->whereNumber('session')->name('talks.store');
            Route::post('sessions/{session}/items', [ConferenceProgramSlotController::class, 'storeItem'])->whereNumber('session')->name('items.store');
            Route::get('sessions/{session}/talks/{slot}', [ConferenceProgramSlotController::class, 'edit'])->whereNumber(['session', 'slot'])->name('talks.edit');
            Route::put('sessions/{session}/talks/{slot}', [ConferenceProgramSlotController::class, 'update'])->whereNumber(['session', 'slot'])->name('talks.update');
            Route::delete('sessions/{session}/talks/{slot}', [ConferenceProgramSlotController::class, 'destroy'])->whereNumber(['session', 'slot'])->name('talks.destroy');
            Route::post('publish', [ConferenceProgramController::class, 'publish'])->name('publish');
            Route::post('offline', [ConferenceProgramController::class, 'offline'])->name('offline');
        });

        // The abstracts of a conference (R4-04). An abstract of another conference answers 404 (scoped bindings).
        // Fixed words come before {abstract}. Deleting is for admins, with the fresh password check (gate first).
        Route::prefix('conference/{conference}/abstracts')->name('admin.conference.abstracts.')->scopeBindings()->group(function () {
            Route::get('/', [ConferenceAbstractController::class, 'index'])->name('index');
            Route::get('new', [ConferenceAbstractController::class, 'create'])->name('create');
            Route::post('new', [ConferenceAbstractController::class, 'store'])->name('store');
            Route::get('publish-drafts', [ConferenceAbstractController::class, 'confirmPublishDrafts'])->name('publish-drafts');
            Route::post('publish-drafts', [ConferenceAbstractController::class, 'publishDrafts'])->name('publish-drafts.store');
            Route::get('{abstract}', [ConferenceAbstractController::class, 'edit'])->whereNumber('abstract')->name('edit');
            Route::put('{abstract}', [ConferenceAbstractController::class, 'update'])->whereNumber('abstract')->name('update');
            // The recording, the transcript and the presenters' agreement (R4-09): a form of its own.
            Route::put('{abstract}/recording', [ConferenceAbstractRecordingController::class, 'update'])->whereNumber('abstract')->name('recording');
            Route::post('{abstract}/publish', [ConferenceAbstractController::class, 'publish'])->whereNumber('abstract')->name('publish');
            Route::post('{abstract}/hide', [ConferenceAbstractController::class, 'hide'])->whereNumber('abstract')->name('hide');
            Route::get('{abstract}/delete', [ConferenceAbstractDeleteController::class, 'confirm'])->whereNumber('abstract')
                ->middleware(['can:administer', 'password.confirm'])->name('delete');
            Route::delete('{abstract}', [ConferenceAbstractDeleteController::class, 'destroy'])->whereNumber('abstract')
                ->middleware(['can:administer', 'password.confirm'])->name('destroy');
        });
    });

    // The submissions of a conference (R5-07), read only: the conference team, the final editor and admins (`see-submissions`),
    // outside the `manage-conference` group. A submission of another conference answers 404 (scoped bindings); a person's own
    // submission answers 403 (the policy), an admin included.
    Route::middleware('can:see-submissions')->prefix('conference/{conference}/submissions')->name('admin.conference.submissions.')->scopeBindings()->group(function () {
        Route::get('/', [ConferenceSubmissionController::class, 'index'])->name('index');
        Route::get('{submission}', [ConferenceSubmissionController::class, 'show'])->whereNumber('submission')
            ->middleware('can:view,submission')->name('show');
    });

    // The reviewers of a submission (R5-08): the conference team and admins (`manage-conference`), and the policy
    // `assignReviewers` (never their own submission, never a draft). A review of another submission answers 404 (scoped bindings).
    Route::middleware('can:manage-conference')->prefix('conference/{conference}/submissions/{submission}/reviewers')->name('admin.conference.submissions.reviewers.')->scopeBindings()->group(function () {
        Route::post('/', [SubmissionReviewerController::class, 'store'])->whereNumber('submission')
            ->middleware('can:assignReviewers,submission')->name('store');
        Route::delete('{review}', [SubmissionReviewerController::class, 'destroy'])->whereNumber(['submission', 'review'])
            ->middleware('can:assignReviewers,submission')->name('destroy');
    });

    // The corresponding author's contact and a new private link (R5-13): the conference team and admins (`manage-conference`), and the
    // policy `changeContact` (never their own submission, an admin included; never a draft). 30 posts an hour per person, both routes together (the named limit `submission-contact`).
    Route::middleware('can:manage-conference')->prefix('conference/{conference}/submissions/{submission}')->name('admin.conference.submissions.')->scopeBindings()->group(function () {
        Route::put('contact', [SubmissionContactController::class, 'contact'])->whereNumber('submission')
            ->middleware(['can:changeContact,submission', 'throttle:submission-contact'])->name('contact');
        Route::post('link', [SubmissionContactController::class, 'link'])->whereNumber('submission')
            ->middleware(['can:changeContact,submission', 'throttle:submission-contact'])->name('link');
    });

    // Deleting a submission on request (R5-13): admins only, the policy `delete` (never their own submission, never a draft), and then the
    // fresh password check. The gates come first, so a wrong role gets 403 and never the password page.
    Route::middleware('can:administer')->prefix('conference/{conference}/submissions/{submission}')->name('admin.conference.submissions.')->scopeBindings()->group(function () {
        Route::get('delete', [SubmissionDeleteController::class, 'confirm'])->whereNumber('submission')
            ->middleware(['can:delete,submission', 'password.confirm'])->name('delete');
        Route::delete('/', [SubmissionDeleteController::class, 'destroy'])->whereNumber('submission')
            ->middleware(['can:delete,submission', 'password.confirm'])->name('destroy');
    });

    // The final decision of a submission (R5-10): the final editor and admins (`decide-submissions`), and the policies of
    // SubmissionPolicy: `decide` (never their own submission, never a draft; not the final editor once the conflict is declared),
    // `declareEditorConflict` (the holder of the final editor role only) and `clearEditorConflict` (admins only). Another
    // conference's submission answers 404 (scoped bindings).
    Route::middleware('can:decide-submissions')->prefix('conference/{conference}/submissions/{submission}')->name('admin.conference.submissions.')->scopeBindings()->group(function () {
        Route::put('decision', [SubmissionDecisionController::class, 'update'])->whereNumber('submission')
            ->middleware('can:decide,submission')->name('decision.update');
        Route::delete('decision', [SubmissionDecisionController::class, 'destroy'])->whereNumber('submission')
            ->middleware('can:decide,submission')->name('decision.destroy');
        // Sending (R5-11): the same gate and policy; the role, the own submission and the conflict are checked again inside the lock.
        Route::post('decision/send', [SubmissionSendController::class, 'send'])->whereNumber('submission')
            ->middleware('can:decide,submission')->name('decision.send');
        Route::post('editor-conflict', [SubmissionDecisionController::class, 'declareConflict'])->whereNumber('submission')
            ->middleware('can:declareEditorConflict,submission')->name('editor-conflict.store');
        Route::delete('editor-conflict', [SubmissionDecisionController::class, 'clearConflict'])->whereNumber('submission')
            ->middleware('can:clearEditorConflict,submission')->name('editor-conflict.destroy');
    });

    // Send all saved decisions (R5-11): the confirmation page and the marking, for the final editor and admins. The job sends.
    // The words `send-all` never match the numeric `{submission}` of the routes above.
    Route::middleware('can:decide-submissions')->prefix('conference/{conference}/submissions')->name('admin.conference.submissions.')->scopeBindings()->group(function () {
        Route::get('send-all', [SubmissionSendController::class, 'confirmAll'])->name('send-all');
        Route::post('send-all', [SubmissionSendController::class, 'sendAll'])->name('send-all.store');
    });

    // Abstract drafts from the accepted submissions (R5-14): the confirmation page and the button, for the conference team and admins.
    // The word `abstracts` never matches the numeric `{submission}` of the routes above.
    Route::middleware('can:manage-conference')->prefix('conference/{conference}/submissions')->name('admin.conference.submissions.')->scopeBindings()->group(function () {
        Route::get('abstracts', [SubmissionAbstractController::class, 'confirm'])->name('abstracts');
        Route::post('abstracts', [SubmissionAbstractController::class, 'store'])->name('abstracts.store');
        // The accepted abstracts as a file for the Book of Abstracts (R5-15).
        Route::get('export.csv', SubmissionExportController::class)->middleware('throttle:submission-export')->name('export');
    });

    // Content tab (R1-01): news and pages, for editors.
    Route::middleware('can:edit-content')->prefix('content')->name('admin.content.')->group(function () {
        Route::get('/', [ContentController::class, 'index'])->name('index');
        Route::get('news/new', [NewsController::class, 'create'])->name('news.create');
        Route::post('news', [NewsController::class, 'store'])->name('news.store');
        Route::get('news/{news}', [NewsController::class, 'edit'])->name('news.edit');
        Route::put('news/{news}', [NewsController::class, 'update'])->name('news.update');
        Route::get('pages/new', [PageController::class, 'create'])->name('pages.create');
        Route::post('pages', [PageController::class, 'store'])->name('pages.store');
        Route::get('pages/{page}', [PageController::class, 'edit'])->name('pages.edit');
        Route::put('pages/{page}', [PageController::class, 'update'])->name('pages.update');
        Route::get('people/new', [TeamMemberController::class, 'create'])->name('people.create');
        Route::post('people', [TeamMemberController::class, 'store'])->name('people.store');
        Route::get('people/{person}', [TeamMemberController::class, 'edit'])->whereNumber('person')->name('people.edit');
        Route::put('people/{person}', [TeamMemberController::class, 'update'])->whereNumber('person')->name('people.update');
        Route::delete('people/{person}', [TeamMemberController::class, 'destroy'])->whereNumber('person')->name('people.destroy');
        // R8-18: link an About Us entry to a member account, and unlink it.
        Route::put('people/{person}/account', [TeamMemberController::class, 'link'])->whereNumber('person')->name('people.link');
        Route::delete('people/{person}/account', [TeamMemberController::class, 'unlink'])->whereNumber('person')->name('people.unlink');
        Route::get('notices/new', [NoticeAdminController::class, 'create'])->name('notices.create');
        Route::post('notices', [NoticeAdminController::class, 'store'])->name('notices.store');
        Route::get('notices/{notice}', [NoticeAdminController::class, 'edit'])->name('notices.edit');
        Route::put('notices/{notice}', [NoticeAdminController::class, 'update'])->name('notices.update');
        Route::delete('notices/{notice}', [NoticeAdminController::class, 'destroy'])->name('notices.destroy');
        Route::get('events/new', [EventAdminController::class, 'create'])->name('events.create');
        Route::post('events', [EventAdminController::class, 'store'])->name('events.store');
        Route::get('events/{event}', [EventAdminController::class, 'edit'])->name('events.edit');
        Route::put('events/{event}', [EventAdminController::class, 'update'])->name('events.update');
        Route::delete('events/{event}', [EventAdminController::class, 'destroy'])->name('events.destroy');
        // R6-04: the editor's check of press headlines. `press/sources` and `press/show-page` never match the numeric `{item}`.
        Route::get('press', [PressCheckController::class, 'index'])->name('press.index');
        Route::post('press/show-page', [PressCheckController::class, 'showPage'])->name('press.show-page');
        Route::post('press/{item}/show', [PressCheckController::class, 'show'])->where('item', '[0-9]{1,10}')->name('press.show');
        Route::post('press/{item}/leave-out', [PressCheckController::class, 'leaveOut'])->where('item', '[0-9]{1,10}')->name('press.leave-out');
        Route::post('press/{item}/take-down', [PressCheckController::class, 'takeDown'])->where('item', '[0-9]{1,10}')->name('press.take-down');
        // R6-02: the press sources. The word `sources` never matches a numeric id.
        Route::prefix('press/sources')->name('press.sources.')->group(function () {
            Route::get('/', [PressSourceController::class, 'index'])->name('index');
            Route::get('new', [PressSourceController::class, 'create'])->name('create');
            Route::post('/', [PressSourceController::class, 'store'])->name('store');
            Route::get('{source}', [PressSourceController::class, 'edit'])->whereNumber('source')->name('edit');
            Route::put('{source}', [PressSourceController::class, 'update'])->whereNumber('source')->name('update');
            Route::post('{source}/pause', [PressSourceController::class, 'pause'])->whereNumber('source')->name('pause');
            Route::post('{source}/resume', [PressSourceController::class, 'resume'])->whereNumber('source')->name('resume');
            Route::get('{source}/delete', [PressSourceController::class, 'delete'])->whereNumber('source')->name('delete');
            Route::delete('{source}', [PressSourceController::class, 'destroy'])->whereNumber('source')->name('destroy');
            // R6-03: "Collect now". Six an hour per account (the throttle ignores a wrong role, so that one always gets 403).
            Route::post('{source}/fetch', PressFetchController::class)->whereNumber('source')->middleware('throttle:press-fetch')->name('fetch');
        });
    });

    // Database tab (R2-08): the Database Lead and admins correct, hide and show entries.
    Route::middleware('can:manage-database')->prefix('database')->name('admin.database.')->group(function () {
        Route::redirect('/', '/admin/database/queue')->name('index');

        // The queue of found articles (R2-17).
        Route::get('queue', [DatabaseQueueController::class, 'index'])->name('queue');
        Route::get('queue/{candidate}', [DatabaseQueueController::class, 'check'])->whereNumber('candidate')->name('queue.check');
        Route::post('queue/{candidate}/publish', [DatabaseQueueController::class, 'publish'])->whereNumber('candidate')->name('queue.publish');
        Route::post('queue/{candidate}/reject', [DatabaseQueueController::class, 'reject'])->whereNumber('candidate')->name('queue.reject');
        Route::post('queue/{candidate}/undo', [DatabaseQueueController::class, 'undo'])->whereNumber('candidate')->name('queue.undo');

        // The review list of the literature database (R9-12).
        Route::get('review', [DatabaseReviewController::class, 'index'])->name('review');
        Route::post('review/{publication}', [DatabaseReviewController::class, 'decide'])->whereNumber('publication')->name('review.decide');
        Route::post('review/{publication}/undo', [DatabaseReviewController::class, 'undo'])->whereNumber('publication')->name('review.undo');

        Route::get('entries', [DatabaseAdminController::class, 'entries'])->name('entries');
        // Add a publication by DOI or by hand (R2-19).
        Route::get('entries/new', [DatabaseAdminController::class, 'create'])->name('create');
        Route::post('entries/new/fetch', [DatabaseAdminController::class, 'fetch'])->middleware('throttle:20,1,database-fetch')->name('fetch');
        Route::post('entries', [DatabaseAdminController::class, 'store'])->middleware('throttle:20,1,database-add')->name('store');
        Route::get('entries/{publication}', [DatabaseAdminController::class, 'edit'])->whereNumber('publication')->name('edit');
        Route::put('entries/{publication}', [DatabaseAdminController::class, 'update'])->whereNumber('publication')->name('update');
        Route::post('entries/{publication}/hide', [DatabaseAdminController::class, 'hide'])->whereNumber('publication')->name('hide');
        Route::post('entries/{publication}/show', [DatabaseAdminController::class, 'show'])->whereNumber('publication')->name('show');

        // People of the atlas (R9-13). The id stands in the address, never the name.
        Route::get('people', [DatabasePeopleController::class, 'index'])->name('people');
        Route::prefix('people/{person}')->whereNumber('person')->name('people.')->group(function () {
            Route::get('/', [DatabasePeopleController::class, 'show'])->name('show');
            Route::get('objection', [DatabasePeopleController::class, 'objection'])->name('objection');
            Route::post('objection', [DatabasePeopleController::class, 'takeOut'])->name('take-out');
            Route::post('show', [DatabasePeopleController::class, 'release'])->name('release');
            Route::post('separate', [DatabasePeopleController::class, 'separate'])->name('separate');
            Route::middleware(['can:administer', 'password.confirm'])->group(function () {
                Route::get('delete', [DatabasePeopleController::class, 'confirmDelete'])->name('delete');
                Route::delete('/', [DatabasePeopleController::class, 'destroy'])->name('destroy');
            });
        });

        // Problem reports (R2-14).
        Route::get('reports', [DatabaseAdminController::class, 'reports'])->name('reports');
        Route::post('reports/{report}/done', [DatabaseAdminController::class, 'closeReport'])->whereNumber('report')->name('reports.done');

        // Merge duplicates (R2-20). The confirmation and the merge ask for the password; the gate above comes first.
        Route::get('duplicates', [DatabaseDuplicatesController::class, 'index'])->name('duplicates');
        Route::get('duplicates/{first}/{second}', [DatabaseDuplicatesController::class, 'compare'])->whereNumber(['first', 'second'])->name('duplicates.compare');
        Route::get('duplicates/{duplicate}/into/{kept}', [DatabaseDuplicatesController::class, 'confirm'])->whereNumber(['duplicate', 'kept'])
            ->middleware('password.confirm')->name('duplicates.confirm');
        Route::post('duplicates/{duplicate}/into/{kept}', [DatabaseDuplicatesController::class, 'merge'])->whereNumber(['duplicate', 'kept'])
            ->middleware('password.confirm')->name('duplicates.merge');

        // Reading lists (R2-09).
        Route::get('lists', [ReadingListAdminController::class, 'index'])->name('lists');
        Route::get('lists/new', [ReadingListAdminController::class, 'create'])->name('lists.create');
        Route::post('lists', [ReadingListAdminController::class, 'store'])->name('lists.store');
        Route::get('lists/{list}', [ReadingListAdminController::class, 'edit'])->whereNumber('list')->name('lists.edit');
        Route::put('lists/{list}', [ReadingListAdminController::class, 'update'])->whereNumber('list')->name('lists.update');
        Route::post('lists/{list}/publications', [ReadingListAdminController::class, 'add'])->whereNumber('list')->name('lists.add');
        Route::delete('lists/{list}/publications/{publication}', [ReadingListAdminController::class, 'remove'])->whereNumber(['list', 'publication'])->name('lists.remove');
        Route::post('lists/{list}/publish', [ReadingListAdminController::class, 'publish'])->whereNumber('list')->name('lists.publish');
        Route::post('lists/{list}/draft', [ReadingListAdminController::class, 'draft'])->whereNumber('list')->name('lists.draft');
        Route::get('lists/{list}/delete', [ReadingListAdminController::class, 'confirmDelete'])->whereNumber('list')->name('lists.delete');
        Route::delete('lists/{list}', [ReadingListAdminController::class, 'destroy'])->whereNumber('list')->name('lists.destroy');
    });

    // Teaching tab (R3-02): the lecture team and admins keep the teaching library. The autumn program is in the same group (R3-11), the proposals too (R3-17).
    Route::middleware('can:manage-teaching')->prefix('teaching')->name('admin.teaching.')->group(function () {
        Route::redirect('/', '/admin/teaching/proposals')->name('index');
        // Proposals and the eight steps (R3-17). Every {proposal} is numeric. Every action answers with a redirect to the proposal.
        Route::get('proposals', [LectureProposalAdminController::class, 'index'])->name('proposals');
        // R3-20: add a proposal by hand. The fixed address "new" stays above {proposal}; the save is limited per account.
        Route::get('proposals/new', [ManualProposalController::class, 'create'])->name('proposals.create');
        Route::post('proposals', [ManualProposalController::class, 'store'])->middleware('throttle:30,60,teaching-proposal-add')->name('proposals.store');
        Route::get('proposals/{proposal}', [LectureProposalAdminController::class, 'show'])->whereNumber('proposal')->name('proposals.show');
        Route::get('proposals/{proposal}/slides', [ProposalSlidesController::class, 'download'])->whereNumber('proposal')->name('proposals.slides');
        Route::post('proposals/{proposal}/next', [LectureProposalAdminController::class, 'next'])->whereNumber('proposal')->name('proposals.next');
        Route::post('proposals/{proposal}/back', [LectureProposalAdminController::class, 'back'])->whereNumber('proposal')->name('proposals.back');
        Route::post('proposals/{proposal}/outcome', [LectureProposalAdminController::class, 'outcome'])->whereNumber('proposal')->name('proposals.outcome');
        // R3-21: the date of a scheduled proposal in the draft program (an empty value is "No date").
        Route::put('proposals/{proposal}/date', [LectureProposalAdminController::class, 'date'])->whereNumber('proposal')->name('proposals.date');
        Route::post('proposals/{proposal}/reopen', [LectureProposalAdminController::class, 'reopen'])->whereNumber('proposal')->name('proposals.reopen');
        Route::post('proposals/{proposal}/feedback', [LectureProposalAdminController::class, 'feedback'])->whereNumber('proposal')->name('proposals.feedback');
        Route::put('proposals/{proposal}/owner', [LectureProposalAdminController::class, 'owner'])->whereNumber('proposal')->name('proposals.owner');
        Route::put('proposals/{proposal}/notes', [LectureProposalAdminController::class, 'notes'])->whereNumber('proposal')->name('proposals.notes');
        // R3-18: a new private link, a changed name or address, and deleting spam (the gate of this group comes before the password check).
        Route::post('proposals/{proposal}/link', [ProposalContactController::class, 'link'])->whereNumber('proposal')->name('proposals.link');
        Route::put('proposals/{proposal}/contact', [ProposalContactController::class, 'contact'])->whereNumber('proposal')->name('proposals.contact');
        Route::get('proposals/{proposal}/delete', [ProposalDeleteController::class, 'confirm'])->whereNumber('proposal')
            ->middleware('password.confirm')->name('proposals.delete');
        Route::delete('proposals/{proposal}', [ProposalDeleteController::class, 'destroy'])->whereNumber('proposal')
            ->middleware('password.confirm')->name('proposals.destroy');
        // The autumn program (R3-11): series, their lectures, publishing. Every {series} and {lecture} is numeric.
        Route::get('program', [LectureSeriesAdminController::class, 'show'])->name('program');
        Route::post('program', [LectureSeriesAdminController::class, 'store'])->name('program.store');
        Route::put('program/series/{series}', [LectureSeriesAdminController::class, 'update'])->whereNumber('series')->name('program.update');
        Route::post('program/series/{series}/publish', [LectureSeriesAdminController::class, 'publish'])->whereNumber('series')->name('program.publish');
        // R3-21: "Publish the program" copies the draft speakers of the lectures ahead into the public copy.
        Route::post('program/series/{series}/publish-program', [LectureSeriesAdminController::class, 'publishProgram'])->whereNumber('series')->name('program.publish-program');
        Route::post('program/series/{series}/draft', [LectureSeriesAdminController::class, 'draft'])->whereNumber('series')->name('program.draft');
        Route::post('program/series/{series}/lectures', [SeriesLectureAdminController::class, 'store'])->whereNumber('series')->name('program.lectures.store');
        Route::get('program/lectures/{lecture}', [SeriesLectureAdminController::class, 'edit'])->whereNumber('lecture')->name('program.lectures.edit');
        Route::put('program/lectures/{lecture}', [SeriesLectureAdminController::class, 'update'])->whereNumber('lecture')->name('program.lectures.update');
        Route::delete('program/lectures/{lecture}', [SeriesLectureAdminController::class, 'destroy'])->whereNumber('lecture')->name('program.lectures.destroy');
        Route::get('library', [TeachingUnitAdminController::class, 'library'])->name('library');
        Route::post('library', [TeachingUnitAdminController::class, 'store'])->name('store');
        // R3-24: a teaching unit from a proposal, and the speaker's changes into the unit's draft.
        Route::post('proposals/{proposal}/unit', [ProposalUnitController::class, 'store'])->whereNumber('proposal')->name('proposals.unit');
        Route::post('units/{unit}/accept', [ProposalUnitController::class, 'accept'])->whereNumber('unit')->name('units.accept');
        Route::get('units/{unit}', [TeachingUnitAdminController::class, 'edit'])->whereNumber('unit')->name('units.edit');
        Route::put('units/{unit}', [TeachingUnitAdminController::class, 'update'])->whereNumber('unit')->name('units.update');
        Route::get('units/{unit}/preview', [TeachingUnitAdminController::class, 'preview'])->whereNumber('unit')->name('units.preview');
        // Readings in the draft, publishing and taking offline (R3-03). Every {unit} and {publication} is numeric.
        Route::post('units/{unit}/readings', [TeachingUnitAdminController::class, 'addReading'])->whereNumber('unit')->name('units.readings.add');
        Route::post('units/{unit}/readings/move', [TeachingUnitAdminController::class, 'moveReading'])->whereNumber('unit')->name('units.readings.move');
        Route::delete('units/{unit}/readings/{publication}', [TeachingUnitAdminController::class, 'removeReading'])->whereNumber(['unit', 'publication'])->name('units.readings.remove');
        // R4-21: the abstract of the talk, outside the draft.
        Route::post('units/{unit}/abstract', [TeachingUnitAbstractController::class, 'link'])->whereNumber('unit')->name('units.abstract.link');
        Route::delete('units/{unit}/abstract', [TeachingUnitAbstractController::class, 'unlink'])->whereNumber('unit')->name('units.abstract.unlink');
        Route::post('units/{unit}/publish', [TeachingUnitAdminController::class, 'publish'])->whereNumber('unit')->name('units.publish');
        Route::post('units/{unit}/offline', [TeachingUnitAdminController::class, 'offline'])->whereNumber('unit')->name('units.offline');
        // Speaker permissions, slides and deleting a unit (R3-05). The two delete addresses are for admins only: the gate comes first, then the fresh password check.
        Route::put('units/{unit}/permissions', [TeachingUnitPermissionsController::class, 'update'])->whereNumber('unit')->name('units.permissions');
        Route::get('units/{unit}/slides', [TeachingUnitSlidesController::class, 'download'])->whereNumber('unit')->name('units.slides.download');
        Route::post('units/{unit}/slides', [TeachingUnitSlidesController::class, 'store'])->whereNumber('unit')->name('units.slides.store');
        Route::delete('units/{unit}/slides', [TeachingUnitSlidesController::class, 'destroy'])->whereNumber('unit')->name('units.slides.destroy');
        Route::get('units/{unit}/delete', [TeachingUnitDeleteController::class, 'confirm'])->whereNumber('unit')
            ->middleware(['can:administer', 'password.confirm'])->name('units.delete');
        Route::delete('units/{unit}', [TeachingUnitDeleteController::class, 'destroy'])->whereNumber('unit')
            ->middleware(['can:administer', 'password.confirm'])->name('units.destroy');
    });

    // System tab (R0-11): an admin sends a test e-mail to their own address.
    Route::post('system/test-mail', [SystemController::class, 'testMail'])
        ->middleware(['can:administer', 'throttle:5,1,test-mail'])->name('admin.system.test-mail');

    // Logs list on the System tab (R1-39): read-only, admins only. Four lists, one address each. An unknown {log} is a 404 in the controller, after the role checks.
    Route::middleware('can:administer')->prefix('system/logs')->name('admin.system.logs.')->group(function () {
        Route::redirect('/', '/admin/system/logs/members')->name('index');
        Route::get('{log}', [LogsController::class, 'index'])->name('show');
    });

    // Assembly tab (R8-07): the admins prepare a General Assembly. The gate is route middleware, but an unknown id answers 404 before the gate (the binding runs first), as on the other tabs.
    Route::middleware('can:run-assembly')->prefix('assembly')->name('admin.assembly.')->group(function () {
        Route::get('/', [AssemblyAdminController::class, 'index'])->name('index');
        Route::get('new', [AssemblyAdminController::class, 'create'])->name('create');
        Route::post('/', [AssemblyAdminController::class, 'store'])->name('store');
        Route::get('{assembly}', [AssemblyAdminController::class, 'edit'])->whereNumber('assembly')->name('edit');
        Route::put('{assembly}', [AssemblyAdminController::class, 'update'])->whereNumber('assembly')->name('update');
        Route::delete('{assembly}', [AssemblyAdminController::class, 'destroy'])->whereNumber('assembly')->name('destroy');
        Route::get('{assembly}/cancel', [AssemblyAdminController::class, 'confirmCancel'])->whereNumber('assembly')->name('cancel');
        Route::post('{assembly}/cancel', [AssemblyAdminController::class, 'cancel'])->whereNumber('assembly')->name('cancel.store');
        // The invitation (R8-08): the gate first, then the fresh password check, so a wrong role gets 403 and never sees the password page.
        Route::get('{assembly}/invite', [AssemblyInvitationController::class, 'confirm'])->whereNumber('assembly')
            ->middleware('password.confirm')->name('invite');
        Route::post('{assembly}/invite', [AssemblyInvitationController::class, 'send'])->whereNumber('assembly')
            ->middleware('password.confirm')->name('invite.store');
        // Start, end and attendance (R8-10): no fresh password check.
        Route::post('{assembly}/open', [AssemblyAttendanceController::class, 'open'])->whereNumber('assembly')->name('open');
        Route::post('{assembly}/end', [AssemblyAttendanceController::class, 'end'])->whereNumber('assembly')->name('end');
        Route::get('{assembly}/attendance', [AssemblyAttendanceController::class, 'show'])->whereNumber('assembly')->name('attendance');
        // The record (R8-15): the result sheet, the names of the chair and the minute taker, the signed minutes. No fresh password check.
        Route::get('{assembly}/result-sheet', [AssemblyRecordController::class, 'sheet'])->whereNumber('assembly')->name('result-sheet');
        Route::put('{assembly}/record-names', [AssemblyRecordController::class, 'names'])->whereNumber('assembly')->name('record-names');
        Route::post('{assembly}/minutes', [AssemblyRecordController::class, 'minutes'])->whereNumber('assembly')->name('minutes');
        // "Update the board list" (R8-20): the gate `run-assembly` (the group), then `administer`, then the fresh password check, so a wrong role gets 403 and never sees the password page.
        Route::get('{assembly}/board', [AssemblyBoardController::class, 'show'])->whereNumber('assembly')->middleware(['can:administer', 'password.confirm'])->name('board');
        Route::post('{assembly}/board', [AssemblyBoardController::class, 'apply'])->whereNumber('assembly')->middleware(['can:administer', 'password.confirm'])->name('board.apply');
        Route::post('{assembly}/attendance', [AssemblyAttendanceController::class, 'add'])->whereNumber('assembly')->name('attendance.add');
        Route::post('{assembly}/attendance/{attendance}/remove', [AssemblyAttendanceController::class, 'remove'])
            ->whereNumber(['assembly', 'attendance'])->name('attendance.remove');

        // The votes of an assembly (R8-12): no fresh password check. The bindings are scoped: a vote of another assembly and a candidate of another vote answer 404.
        Route::scopeBindings()->prefix('{assembly}/votes')->whereNumber('assembly')->name('votes.')->group(function () {
            Route::get('new', [AssemblyVoteController::class, 'create'])->name('create');
            Route::post('new', [AssemblyVoteController::class, 'store'])->name('store');
            Route::get('{vote}', [AssemblyVoteController::class, 'edit'])->whereNumber('vote')->name('edit');
            Route::put('{vote}', [AssemblyVoteController::class, 'update'])->whereNumber('vote')->name('update');
            Route::put('{vote}/subject', [AssemblyVoteController::class, 'subject'])->whereNumber('vote')->name('subject');
            Route::post('{vote}/candidates', [AssemblyVoteController::class, 'addCandidate'])->whereNumber('vote')->name('candidates.add');
            Route::post('{vote}/candidates/{candidate}/remove', [AssemblyVoteController::class, 'removeCandidate'])
                ->whereNumber(['vote', 'candidate'])->name('candidates.remove');
            Route::post('{vote}/left-out', [AssemblyVoteController::class, 'leaveOut'])->whereNumber('vote')->name('left-out.add');
            Route::post('{vote}/left-out/{member}/remove', [AssemblyVoteController::class, 'takeBack'])
                ->whereNumber(['vote', 'member'])->name('left-out.remove');
            Route::post('{vote}/open', [AssemblyVoteController::class, 'open'])->whereNumber('vote')->name('open');
            Route::post('{vote}/close', [AssemblyVoteController::class, 'close'])->whereNumber('vote')->name('close');
            // The result (R8-14): the gate first, then the fresh password check, so a wrong role gets 403 and never sees the password page. The acceptance has no password check.
            Route::get('{vote}/confirm', [AssemblyVoteController::class, 'confirmPage'])->whereNumber('vote')->middleware('password.confirm')->name('confirm');
            Route::post('{vote}/confirm', [AssemblyVoteController::class, 'confirm'])->whereNumber('vote')->middleware('password.confirm')->name('confirm.store');
            Route::post('{vote}/candidates/{candidate}/accepted', [AssemblyVoteController::class, 'accepted'])
                ->whereNumber(['vote', 'candidate'])->name('candidates.accepted');
            // The kind of membership from a passed result (R8-16): the gate `run-assembly` (the group), then `manage-members`, then the fresh password check. POST only.
            Route::post('{vote}/apply', [AssemblyVoteController::class, 'apply'])->whereNumber('vote')->middleware(['can:manage-members', 'password.confirm'])->name('apply');
            Route::get('{vote}/cancel', [AssemblyVoteController::class, 'confirmCancel'])->whereNumber('vote')->name('cancel');
            Route::post('{vote}/cancel', [AssemblyVoteController::class, 'cancel'])->whereNumber('vote')->name('cancel.store');
        });
    });

    Route::get('{tab}', [AdminAreaController::class, 'show'])->whereAlpha('tab')->name('admin.tab');
});

// Addresses of the old website (R1-18): permanent redirects from config/redirects.php.
foreach (config('redirects', []) as $old => $new) {
    Route::permanentRedirect(trim($old, '/'), $new);
}

// Old news addresses such as /2026/08/10/post-name/ lead to the post of the same name.
Route::get('{year}/{month}/{day}/{slug}', [PublicNewsController::class, 'oldAddress'])
    ->where(['year' => '\\d{4}', 'month' => '\\d{2}', 'day' => '\\d{2}', 'slug' => '[a-z0-9-]+'])->name('old.news');

// Numbers in addresses have at most 18 digits (R1-83): a longer one does not fit into a whole number and would end in an error page.
foreach (Route::getRoutes()->getRoutes() as $route) {
    foreach (array_keys($route->wheres, '[0-9]+', true) as $name) {
        $route->where($name, '[0-9]{1,18}');
    }
}
