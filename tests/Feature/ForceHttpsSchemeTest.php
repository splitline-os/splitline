<?php

use App\Models\Activity;
use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\URL;

afterEach(function () {
    URL::forceScheme(null);
});

function invokeAppServiceProviderConfigureDefaults(): void
{
    $method = new ReflectionMethod(AppServiceProvider::class, 'configureDefaults');
    $method->setAccessible(true);
    $method->invoke(new AppServiceProvider(app()));
}

it('forces https URLs and redirects when APP_URL uses https even on plain HTTP requests', function () {
    config([
        'app.url' => 'HTTPS://splitline.example.com',
        'app.trusted_proxies' => null,
    ]);

    invokeAppServiceProviderConfigureDefaults();

    expect(URL::to('/activities'))->toStartWith('https://')
        ->and(route('activities.index'))->toStartWith('https://')
        ->and(URL::to('/activities'))->not->toStartWith('http://');

    $activity = Activity::factory()->create();

    $response = $this->delete(route('activities.destroy', $activity));

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toStartWith('https://')
        ->and($response->headers->get('Location'))->toEndWith('/activities')
        ->and(Activity::withExcluded()->whereKey($activity->id)->exists())->toBeFalse();
});

it('does not force https when APP_URL uses http', function () {
    URL::forceScheme(null);

    config([
        'app.url' => 'http://localhost:8080',
        'app.trusted_proxies' => null,
    ]);

    invokeAppServiceProviderConfigureDefaults();

    expect(URL::to('/activities'))->toStartWith('http://')
        ->and(route('activities.index'))->toStartWith('http://')
        ->and(URL::to('/activities'))->not->toStartWith('https://');
});
