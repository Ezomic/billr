<?php

declare(strict_types=1);

it('marks the session cookie secure even on a plain http request', function () {
    $url = preg_replace('#^https://#', 'http://', route('login'));

    $response = $this->get((string) $url)->assertOk();

    expect($response->getCookie(config('session.cookie'), decrypt: false)?->isSecure())->toBeTrue();
});
