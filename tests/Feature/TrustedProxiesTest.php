<?php

afterEach(fn () => putenv('TRUSTED_PROXIES'));

it('treats forwarded https as secure when proxies are trusted', function () {
    putenv('TRUSTED_PROXIES=*');
    $this->refreshApplication();

    $this->get('/up', ['X-Forwarded-Proto' => 'https'])->assertOk();

    expect(request()->isSecure())->toBeTrue();
});

it('ignores forwarded headers when no proxy is trusted', function () {
    putenv('TRUSTED_PROXIES');
    $this->refreshApplication();

    $this->get('/up', ['X-Forwarded-Proto' => 'https'])->assertOk();

    expect(request()->isSecure())->toBeFalse();
});
