<?php

use App\Enums\ProposalStatus;
use App\Enums\RoundPhase;
use App\Models\Payment;
use App\Models\Round;
use App\Models\User;
use Database\Seeders\DemoSeeder;

/**
 * The main steps of a round on a phone: whatever people tap lies within
 * the screen instead of in a table to scroll sideways.
 */
beforeEach(function () {
    $this->seed(DemoSeeder::class);
});

function demoUser(string $firstName): User
{
    return User::where('email', mb_strtolower($firstName).'@foodpecker.test')->firstOrFail();
}

/**
 * JavaScript telling whether the first visible element matching the selector
 * (and text) lies within the width of the screen — and the page itself
 * doesn't scroll sideways.
 */
function isWithinScreen(string $selector, ?string $text = null): string
{
    $selector = json_encode($selector);
    $text = json_encode($text);

    return <<<JS
        (() => {
            const element = Array.from(document.querySelectorAll({$selector}))
                .find((element) => element.getBoundingClientRect().width > 0 && ({$text} === null || element.innerText.trim() === {$text}));
            const box = element?.getBoundingClientRect();

            return !! box && box.left >= 0 && box.right <= innerWidth
                && document.documentElement.scrollWidth <= innerWidth;
        })()
    JS;
}

/**
 * JavaScript telling whether a text shows in full on one line of the screen.
 */
function isReadableOnOneLine(string $text): string
{
    $text = json_encode($text);

    return <<<JS
        (() => {
            const element = Array.from(document.querySelectorAll('span'))
                .find((element) => element.getBoundingClientRect().width > 0 && element.innerText.trim() === {$text});
            const box = element?.getBoundingClientRect();

            return !! box && box.left >= 0 && box.right <= innerWidth
                && box.height <= parseFloat(getComputedStyle(element).lineHeight) * 1.5;
        })()
    JS;
}

/**
 * The spring round with its first proposal as the final order and open
 * payments for two participants.
 */
function springRoundInPayment(): Round
{
    $round = Round::where('title', 'Frühjahr-Bestellung 2026')->firstOrFail();
    $proposal = $round->proposals()->where('title', 'like', 'Vorschlag A%')->firstOrFail();
    $proposal->update(['status' => ProposalStatus::Chosen]);
    $round->update(['chosen_proposal_id' => $proposal->id, 'phase' => RoundPhase::Payment]);

    Payment::create(['round_id' => $round->id, 'user_id' => demoUser('Aylin')->id, 'amount_cents' => 4250]);
    Payment::create(['round_id' => $round->id, 'user_id' => demoUser('Jonas')->id, 'amount_cents' => 3180]);

    return $round;
}

it('lets a participant vote on every position on a phone', function () {
    $round = Round::where('title', 'Frühjahr-Bestellung 2026')->firstOrFail();
    $this->actingAs(demoUser('Jonas'));

    visit("/g/speisekammer-schoeneberg/rounds/{$round->id}?phase=finalizing")->on()->mobile()
        ->assertSee('Du zahlst')
        ->assertScript(isWithinScreen('button', '👍'), true)
        ->assertScript(isWithinScreen('button', '👎'), true)
        ->assertNoJavaScriptErrors();
});

it('lets the lead change everybody\'s wishes on a phone', function () {
    $round = Round::where('title', 'Sommer-Bestellung 2026')->firstOrFail();
    $this->actingAs(demoUser('Tobias'));

    visit("/g/hofgemeinschaft-lichtenrade/rounds/{$round->id}")->on()->mobile()
        ->assertSeeIn('.fi-topbar', 'Hofgemeinschaft Lichtenrade')
        ->assertScript(isWithinScreen('button[aria-label="Menge von Tobias ändern"]'), true)
        ->assertScript(isWithinScreen('button[aria-label="Menge von Kira ändern"]'), true)
        ->assertNoJavaScriptErrors();
});

it('shows the bank details to copy on a phone', function () {
    $round = springRoundInPayment();
    $this->actingAs(demoUser('Aylin'));

    visit("/g/speisekammer-schoeneberg/rounds/{$round->id}")->on()->mobile()
        ->assertScript(isReadableOnOneLine('DE33 1002 0500 0001 2345 67'), true)
        ->assertScript(isWithinScreen('button', 'kopieren'), true)
        ->assertNoJavaScriptErrors();
});

it('lets the lead tick off payments on a phone', function () {
    $round = springRoundInPayment();
    $this->actingAs(demoUser('Marie'));

    visit("/g/speisekammer-schoeneberg/rounds/{$round->id}")->on()->mobile()
        ->assertScript(isWithinScreen('button', 'Bezahlt'), true)
        ->assertNoJavaScriptErrors();
});

it('keeps the buttons of the cart and the member list on a phone\'s screen', function () {
    $this->actingAs(demoUser('Marie'));

    visit('/g/hofgemeinschaft-lichtenrade/my-cart')->on()->mobile()
        ->assertScript(isWithinScreen('button', 'Entfernen'), true)
        ->assertNoJavaScriptErrors();

    visit('/g/speisekammer-schoeneberg/members')->on()->mobile()
        ->assertScript(isWithinScreen('button', 'Entfernen'), true)
        ->assertNoJavaScriptErrors();
});
