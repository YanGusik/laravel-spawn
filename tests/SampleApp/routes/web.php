<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Spawn\Laravel\Tests\SampleApp\App\Author;
use Spawn\Laravel\Tests\SampleApp\App\CurrentUser;
use Spawn\Laravel\Tests\SampleApp\App\Gateway;
use Spawn\Laravel\Tests\SampleApp\App\KeptUser;
use Spawn\Laravel\Tests\SampleApp\App\Locates;
use Spawn\Laravel\Tests\SampleApp\App\Order;
use Spawn\Laravel\Tests\SampleApp\App\OrderMail;
use Spawn\Laravel\Tests\SampleApp\App\OrderPlaced;
use Spawn\Laravel\Tests\SampleApp\App\ShipOrder;
use Spawn\Laravel\Tests\SampleApp\App\Tenant;
use Spawn\Laravel\Tests\SampleApp\App\Visitor;

Route::get('/login', fn () => 'login form')->name('login');

Route::post('/login', function (Request $request) {
    $credentials = $request->validate(['email' => 'required|email', 'password' => 'required']);

    if (! Auth::attempt($credentials)) {
        return back()->withErrors(['email' => 'These credentials do not match our records.']);
    }

    $request->session()->regenerate();

    return redirect()->intended('/dashboard');
})->middleware('throttle:login');

Route::middleware('auth')->group(function () {
    Route::get('/members', fn () => 'members only');
    Route::get('/dashboard', fn (Request $request) => 'Hello '.$request->user()->name);

    Route::post('/logout', function (Request $request) {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login')->with('status', 'Signed out');
    });
});

// Signs a user in for this request alone, as a token guard does.
Route::get('/once/{id}', fn (int $id) => Auth::onceUsingId($id) ? Auth::user()->name : 'nobody');
Route::get('/whoami', fn () => Auth::user()?->name ?? 'guest');

Route::get('/visits', function (Request $request) {
    $request->session()->increment('visits');

    return (string) $request->session()->get('visits');
});

Route::post('/orders', function (Request $request) {
    $order = DB::transaction(function () use ($request) {
        $order = Order::create(['item' => $request->input('item')]);
        ShipOrder::dispatch($order->id)->afterCommit();

        return $order;
    });

    event(new OrderPlaced($order->id));
    Mail::to('buyer@example.com')->send(new OrderMail());

    return response()->json(['id' => $order->id], 201);
});
Route::get('/orders', fn () => Order::pluck('item'));

Route::get('/weather', fn () => Http::get('https://weather.test/today')->json('sky'));
Route::get('/charge', fn (Gateway $gateway) => $gateway->charge(5));
Route::get('/cookie', fn () => (string) Cookie::hasQueued('seen'));
Route::get('/cached', fn () => Cache::remember('answer', 60, fn () => (string) random_int(1, PHP_INT_MAX)));
Route::get('/cached-user', fn (Request $request) => Cache::remember('user', 60, fn () => $request->user())->name);
Route::get('/now', fn () => now()->toDateString());
Route::get('/month', fn () => now()->setDate(2026, 3, 1)->translatedFormat('F'));
Route::get('/console', fn () => var_export(app()->runningInConsole(), true));

Route::get('/settings', fn () => [
    'name' => config('app.name'), 'debug_note' => config('app.note'), 'locale' => app()->getLocale(),
]);
Route::get('/settings/change', function () {
    config(['app.note' => 'left by a request']);
    app()->setLocale('fr');

    return config('app.note');
});

Route::get('/author', fn (Author $author) => $author->name());
Route::get('/author/prefix/{prefix}', function (Author $author, string $prefix) {
    $author->prefix = $prefix.' ';
});
Route::get('/locator', fn (Locates $locator) => $locator === app(Locates::class) ? 'same' : 'another');
Route::get('/tenant-replaced', function () {
    $tenant = new Tenant();
    $tenant->name = 'replaced';
    app()->instance(Tenant::class, $tenant);
});
Route::get('/traced/{id}', function (string $id) {
    Context::add('trace_id', $id);

    return Context::get('tenant', 'none');
});
Route::get('/visitor', fn (Visitor $visitor) => $visitor === app(Visitor::class) ? 'same' : 'another');
Route::get('/author/items', fn (Author $author) => $author->items());
Route::get('/second', fn () => Auth::user()->name)->middleware('auth:second');

Route::get('/tenant', fn (Tenant $tenant) => $tenant->name ?? 'none');
Route::get('/tenant/{name}', function (Tenant $tenant, string $name) {
    $tenant->name = $name;

    return $tenant->name;
})->name('tenant');
Route::get('/link', fn () => route('tenant'));

Route::post('/tenant/note/{text}', function (Tenant $tenant, string $text) {
    $tenant->notes->push($text);

    return $tenant->notes->implode(',');
});

// Coroutines of the request's own.
Route::get('/spawn/orders', fn () => \Async\await(\Async\spawn(fn () => Order::count())));
Route::get('/spawn/audit', function () {
    \Async\spawn(function () {
        \Async\delay(20);
        Cache::put('audit', Auth::user()?->name);
    });

    return 'accepted';
});

// Defects only a worker has.
Route::get('/broken/whoami', fn (CurrentUser $user) => $user->name() ?? 'guest');
Route::get('/broken/kept-user', fn (KeptUser $kept) => ($kept->user ??= Auth::user())->name);
Route::get('/broken/replaced', function () {
    app()->instance(CurrentUser::class, new CurrentUser(app('auth')));

    return 'replaced';
});
Route::get('/broken/kept-session', function (Request $request, KeptUser $kept) {
    $kept->session = $request->session();

    return 'kept';
});
Route::get('/broken/current-user', fn () => app('current_user')->name);
Route::get('/broken/whoami/fail', fn (CurrentUser $user) => throw new RuntimeException('after '.$user->name()));
Route::post('/broken/orders', function (Request $request) {
    DB::beginTransaction();
    Order::create(['item' => $request->input('item')]);

    return 'saved';
});
