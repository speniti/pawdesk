<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Database\Eloquent\Model;

test('preventLazyLoading stays strict when the app runs in production', function () {
    // #216: la severità era invertita — prevent in dev/test, permissivo in
    // produzione (i lazy load passavano in silenzio esattamente dove un
    // N+1 pesa di più). L'igiene deve reggere ovunque: ri-boot del
    // provider con l'ambiente production simulato. Lo swap è su
    // $app['env'] e NON su config('app.env'): environment()/isProduction()
    // leggono il container — un futuro refactor verso config() vacuerebbe
    // il test in silenzio (re-review r3, code-reviewer).
    $this->app['env'] = 'production';

    (new AppServiceProvider($this->app))->boot();

    expect(Model::preventsLazyLoading())->toBeTrue();
});
