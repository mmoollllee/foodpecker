<?php

it('lets phones add Foodpecker to the home screen with its name and icon', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('<link rel="manifest" href="'.asset('manifest.json').'">', escape: false)
        ->assertSee('<link rel="apple-touch-icon" href="'.asset('apple-touch-icon.png').'">', escape: false)
        ->assertSee('<link rel="icon" href="'.asset('favicon.svg').'" />', escape: false);

    $manifest = json_decode(file_get_contents(public_path('manifest.json')), associative: true, flags: JSON_THROW_ON_ERROR);

    expect($manifest)
        ->name->toBe('Foodpecker')
        ->start_url->toBe('/')
        ->display->toBe('minimal-ui')
        ->and(public_path('apple-touch-icon.png'))->toBeFile()
        ->and(public_path('favicon.svg'))->toBeFile();

    // Apache serves its own symbols under /icons/ on the server, which hides a folder of that name.
    foreach ($manifest['icons'] as $icon) {
        expect(public_path($icon['src']))->toBeFile()
            ->and($icon['src'])->not->toStartWith('icons/');
    }
});
