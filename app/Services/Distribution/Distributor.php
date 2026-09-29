<?php

namespace App\Services\Distribution;

use App\Models\CartItem;
use App\Services\Money\Money;

/**
 * Turns the wishes for a product (exact amounts and flexible ranges) into
 * packages to order and the share everybody gets.
 *
 *   - Portioned products (flour, rice, mustard by the jar): the packages
 *     are shared out in portions. Exact wishes and amounts set by hand are
 *     handed out as they are, the rest goes to the flexible people in
 *     proportion to their room, snapped to the portion size. Everybody
 *     pays the same mixed price per unit. Who wants their exact amount in
 *     whole packages ("1 × 25 kg Sack, 1 × 5 kg abgepackt") gets them
 *     unopened and pays for them; the others share the rest.
 *   - Whole packages (spaghetti in 250 g and 2 kg bags): everybody gets
 *     their own packages — of the size they prefer, or the combination
 *     that fits their wish best — and pays for them.
 *
 * What nobody wants within their maximum stays over and is paid by all in
 * proportion to their shares. The algorithm is deterministic and easy to
 * follow — not optimal, and the proposer can always correct it by hand.
 *
 * A round may allow a tolerance for exact wishes ("±20 %"): when the wishes
 * don't add up to whole packages, exact wishes become ranges around them,
 * so the packages fit and everybody gets about the same share more or less.
 * Wishes that fit stay exactly as they are, and so do wishes for exactly
 * this amount and for whole packages.
 */
class Distributor
{
    private const EPSILON = 0.001;

    public function __construct(private PackageMixer $mixer) {}

    /**
     * @param  array<int, Demand>  $demands
     * @param  array<int, PackageOption>  $options
     * @param  float|null  $portionSize  Null: every package goes whole to one person.
     * @param  array<int, int>|null  $fixedCounts  Package counts by price tier id, fixed by hand.
     * @param  float|null  $roundingStep  Coarser step for the flexible shares, e.g. whole kilograms.
     * @param  float  $tolerance  How far exact wishes may move so packages fit, e.g. 0.2 for ±20 %.
     */
    public function distribute(
        array $demands,
        array $options,
        ?float $portionSize,
        string $unit = '',
        ?array $fixedCounts = null,
        ?float $roundingStep = null,
        float $tolerance = 0.0,
    ): DistributionResult {
        if ($demands === []) {
            return new DistributionResult(new PackageMix, [], ['Keine Warenkorb-Einträge.']);
        }

        return $portionSize !== null && $portionSize > 0
            ? $this->portions($demands, $options, $portionSize, $unit, $fixedCounts, $roundingStep, $tolerance)
            : $this->wholePackages($demands, $options, $unit, $tolerance);
    }

    /**
     * @param  array<int, Demand>  $demands
     * @param  array<int, PackageOption>  $options
     * @param  array<int, int>|null  $fixedCounts
     */
    private function portions(array $demands, array $options, float $portionSize, string $unit, ?array $fixedCounts, ?float $roundingStep, float $tolerance): DistributionResult
    {
        $notes = [];
        $order = array_flip(array_map(fn (Demand $demand): int => $demand->userId, $demands));
        $fixed = $fixedCounts !== null ? $this->countsOf($this->mixer->fixed($options, $fixedCounts), $options) : null;

        [$whole, $reserved, $demands] = $this->reserveWholePackages($demands, $options, $portionSize, $fixed, $notes);

        // Sizes that go out whole already meet their minimum order.
        $shareOptions = $options;

        foreach (array_keys($reserved) as $index) {
            $shareOptions[$index] = $options[$index]->withoutMinimumOrder();
        }

        $sumMin = array_sum(array_map(fn (Demand $demand): float => $demand->wantedMin(), $demands));
        $sumMax = array_sum(array_map(fn (Demand $demand): float => $demand->wantedMax(), $demands));

        $mix = $fixed !== null
            ? PackageMix::fromCounts($shareOptions, $this->withoutReserved($fixed, $reserved))
            : $this->mixer->best($shareOptions, $sumMin, $sumMax);

        if ($tolerance > 0 && ! $this->fitsWishes($mix, $sumMin, $sumMax)) {
            $wished = ($sumMin + $sumMax) / 2;
            $demands = array_map(fn (Demand $demand): Demand => $this->widen($demand, $tolerance, $portionSize), $demands);
            $sumMin = array_sum(array_map(fn (Demand $demand): float => $demand->wantedMin(), $demands));
            $sumMax = array_sum(array_map(fn (Demand $demand): float => $demand->wantedMax(), $demands));

            if ($fixed === null) {
                $mix = $this->mixer->best($shareOptions, $sumMin, $sumMax, $wished);
            }
        }

        if ($mix->isEmpty() && $sumMin > self::EPSILON) {
            $notes[] = 'Keine Gebindegröße ist lieferbar.';
        }

        $target = $mix->totalAmount();
        $step = max($portionSize, $roundingStep ?? 0.0);

        /** @var array<int, AllocationLine> $manual */
        $manual = [];
        /** @var array<int, AllocationLine> $flexible */
        $flexible = [];

        foreach ($demands as $demand) {
            $line = new AllocationLine(
                userId: $demand->userId,
                requestedMin: $demand->min,
                requestedMax: $demand->max,
                allocatedQuantity: $demand->manualQuantity ?? 0.0,
                manual: $demand->isManual(),
            );

            if ($demand->isManual()) {
                $manual[] = $line;
            } else {
                $flexible[] = $line;
            }
        }

        $manualSum = array_sum(array_map(fn (AllocationLine $line): float => $line->allocatedQuantity, $manual));
        $remaining = max(0.0, $target - $manualSum);
        $flexibleMin = array_sum(array_map(fn (AllocationLine $line): float => $line->requestedMin, $flexible));

        if ($remaining + self::EPSILON >= $flexibleMin) {
            $this->fillUpToTarget($flexible, $remaining, $flexibleMin, $step);
        } else {
            $this->shrinkToTarget($flexible, $remaining, $flexibleMin, $step);
            $notes[] = sprintf('Es fehlen %s zu den Mindestwünschen.', CartItem::formatAmount($flexibleMin - $remaining, $unit));
        }

        $shared = [...$manual, ...$flexible];
        $lines = [...$whole, ...$shared];
        usort($lines, fn (AllocationLine $a, AllocationLine $b): int => $order[$a->userId] <=> $order[$b->userId]);

        $allocated = array_sum(array_map(fn (AllocationLine $line): float => $line->allocatedQuantity, $shared));
        $overhang = max(0.0, $target - $allocated);
        $shortfall = max(0.0, $allocated - $target);

        if ($overhang > self::EPSILON) {
            $notes[] = sprintf('%s %s übrig, weil niemand mehr möchte — sie werden anteilig mitbezahlt.', CartItem::formatAmount($overhang, $unit), abs($overhang - 1) < 0.0005 ? 'bleibt' : 'bleiben');
        }

        if ($shortfall > self::EPSILON) {
            $notes[] = sprintf('Es sind %s mehr verteilt als bestellt.', CartItem::formatAmount($shortfall, $unit));
        }

        $this->markUnfulfilled($lines);
        $this->assignShares($shared, $mix->totalPriceCents());

        return new DistributionResult($this->withWhole($mix, $shareOptions, $options, $reserved), $lines, array_values(array_unique($notes)), $overhang, $shortfall);
    }

    /**
     * People who want their exact amount in whole packages get them unopened
     * and pay for them: the cheapest combination that holds the amount — 30
     * kg as one 25 kg sack and one 5 kg bag. Only sizes that can be
     * delivered and reach their minimum order with all whole packages
     * together — otherwise the combination is looked for again without
     * them; with the counts fixed by hand only what is still there, in the
     * order of the wishes. If no combination is left, the amount is shared
     * out like any exact wish, but the round's tolerance leaves it alone.
     *
     * @param  array<int, Demand>  $demands
     * @param  array<int, PackageOption>  $options
     * @param  array<int, int>|null  $fixed  Packages by option index, when the lead fixed them.
     * @param  array<int, string>  $notes
     * @return array{0: array<int, AllocationLine>, 1: array<int, int>, 2: array<int, Demand>} The lines of the whole packages, the packages they take by option index, and the demands to share.
     */
    private function reserveWholePackages(array $demands, array $options, float $portionSize, ?array $fixed, array &$notes): array
    {
        $wanted = [];
        $shared = [];
        $left = $fixed;

        foreach ($demands as $i => $demand) {
            if (! $demand->wholePackages || $demand->isManual() || ! $demand->isExact() || $demand->min <= self::EPSILON) {
                $shared[$i] = $demand;

                continue;
            }

            $counts = $this->wholePackageCounts($options, $portionSize, $demand->min, $left);

            if ($counts === null) {
                $shared[$i] = $demand->fixed();
                $notes[] = $fixed === null
                    ? 'Nicht jede ganz gewünschte Menge passt in lieferbare Gebinde — sie wird aufgeteilt.'
                    : 'Die festgelegten Gebinde reichen nicht für alle, die ganze wollen — der Rest wird aufgeteilt.';

                continue;
            }

            $wanted[$i] = $counts;

            if ($left !== null) {
                $left = $this->withoutReserved($left, $counts);
            }
        }

        // Sizes whose minimum order the whole packages don't reach are left out, and the combinations looked for again.
        $excluded = [];

        while (($tooFew = $this->belowMinimumOrder($this->sumCounts($wanted), $options, $fixed)) !== []) {
            $excluded += $tooFew;

            foreach ($wanted as $i => $counts) {
                if (array_intersect_key($counts, $tooFew) === []) {
                    continue;
                }

                $counts = $this->wholePackageCounts(array_diff_key($options, $excluded), $portionSize, $demands[$i]->min);

                if ($counts !== null) {
                    $wanted[$i] = $counts;

                    continue;
                }

                $shared[$i] = $demands[$i]->fixed();
                unset($wanted[$i]);

                foreach (array_keys($tooFew) as $index) {
                    $notes[] = sprintf('%s gibt es erst ab %d Stück — ganz gewünschte werden deshalb aufgeteilt.', $options[$index]->label, $options[$index]->minOrderPackages);
                }
            }
        }

        $reserved = $this->sumCounts($wanted);

        $lines = [];

        foreach ($wanted as $i => $counts) {
            $lines[] = new AllocationLine(
                userId: $demands[$i]->userId,
                requestedMin: $demands[$i]->min,
                requestedMax: $demands[$i]->max,
                allocatedQuantity: array_sum(array_map(fn (int $count, int $index): float => $count * $options[$index]->amount, $counts, array_keys($counts))),
                shareCents: array_sum(array_map(fn (int $count, int $index): int => $count * $options[$index]->priceCents, $counts, array_keys($counts))),
                packageCounts: array_combine(
                    array_map(fn (int $index): int => (int) $options[$index]->priceTierId, array_keys($counts)),
                    array_values($counts),
                ),
            );
        }

        ksort($shared);

        return [$lines, $reserved, array_values($shared)];
    }

    /**
     * The whole packages an amount of a portioned product comes in: the
     * cheapest combination of deliverable sizes that holds it exactly, e.g.
     * one 25 kg sack and one 5 kg bag for 30 kg. At least one of them must
     * be bigger than a portion — whole jars are what everybody gets anyway.
     *
     * @param  array<int, PackageOption>  $options
     * @param  array<int, int>|null  $limits  How many packages of each size are left, by option index.
     * @return array<int, int>|null Package count by option index, biggest size first — null if no combination holds the amount.
     */
    public function wholePackageCounts(array $options, float $portionSize, float $amount, ?array $limits = null): ?array
    {
        $sizes = array_filter(
            $options,
            fn (PackageOption $option, int $index): bool => $option->available
                && $option->priceTierId !== null
                && ($limits === null || ($limits[$index] ?? 0) > 0),
            ARRAY_FILTER_USE_BOTH,
        );

        $mix = $this->mixer->exact($sizes, $amount);
        $counts = $mix === null ? [] : $this->countsOf($mix, $sizes);

        $closesSomething = array_filter(array_keys($counts), fn (int $index): bool => $options[$index]->amount > $portionSize + self::EPSILON) !== [];
        $withinLimits = $limits === null || array_filter($counts, fn (int $count, int $index): bool => $count > ($limits[$index] ?? 0), ARRAY_FILTER_USE_BOTH) === [];

        return $closesSomething && $withinLimits ? $counts : null;
    }

    /**
     * Sizes whose minimum order the given packages don't reach — unless the
     * lead fixed the counts.
     *
     * @param  array<int, int>  $counts  Packages by option index.
     * @param  array<int, PackageOption>  $options
     * @param  array<int, int>|null  $fixed
     * @return array<int, int>
     */
    private function belowMinimumOrder(array $counts, array $options, ?array $fixed): array
    {
        return $fixed !== null ? [] : array_filter(
            $counts,
            fn (int $count, int $index): bool => $count < $options[$index]->minOrderPackages,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * @param  array<int, array<int, int>>  $countsByDemand
     * @return array<int, int> Packages by option index.
     */
    private function sumCounts(array $countsByDemand): array
    {
        $sum = [];

        foreach ($countsByDemand as $counts) {
            foreach ($counts as $index => $count) {
                $sum[$index] = ($sum[$index] ?? 0) + $count;
            }
        }

        return $sum;
    }

    /**
     * The shared packages together with the ones going out whole.
     *
     * @param  array<int, PackageOption>  $shareOptions  The options the shared packages were mixed from.
     * @param  array<int, PackageOption>  $options
     * @param  array<int, int>  $reserved  Whole packages by option index.
     */
    private function withWhole(PackageMix $mix, array $shareOptions, array $options, array $reserved): PackageMix
    {
        if ($reserved === []) {
            return $mix;
        }

        $counts = $reserved;

        foreach ($this->countsOf($mix, $shareOptions) as $index => $count) {
            $counts[$index] = ($counts[$index] ?? 0) + $count;
        }

        return PackageMix::fromCounts($options, $counts);
    }

    /**
     * @param  array<int, PackageOption>  $options  The options the mix was made of.
     * @return array<int, int> Package count by option index.
     */
    private function countsOf(PackageMix $mix, array $options): array
    {
        $counts = [];

        foreach ($mix->lines as $line) {
            $index = array_search($line['option'], $options, true);

            if ($index !== false) {
                $counts[$index] = ($counts[$index] ?? 0) + $line['count'];
            }
        }

        return $counts;
    }

    /**
     * @param  array<int, int>  $counts  Packages by option index.
     * @param  array<int, int>  $reserved
     * @return array<int, int>
     */
    private function withoutReserved(array $counts, array $reserved): array
    {
        foreach ($reserved as $index => $count) {
            $counts[$index] = max(0, ($counts[$index] ?? 0) - $count);
        }

        return $counts;
    }

    /**
     * Everybody gets their own packages. The package counts follow from the
     * people; a minimum order may add packages — first for people whose
     * wish still has room, the rest nobody asked for.
     *
     * @param  array<int, Demand>  $demands
     * @param  array<int, PackageOption>  $options
     */
    private function wholePackages(array $demands, array $options, string $unit, float $tolerance): DistributionResult
    {
        $demands = array_values($demands);
        $notes = [];
        $lines = [];
        $counts = [];

        foreach ($demands as $i => $demand) {
            $personal = $this->optionsFor($demand, $options, $tolerance, $notes);
            $personalMix = $this->mixer->best($personal, $demand->wantedMin(), $demand->wantedMax());

            if ($tolerance > 0 && ! $this->fitsWishes($personalMix, $demand->wantedMin(), $demand->wantedMax())) {
                $wished = ($demand->wantedMin() + $demand->wantedMax()) / 2;
                $demand = $demands[$i] = $this->widen($demand, $tolerance, null);
                $personalMix = $this->mixer->best($personal, $demand->wantedMin(), $demand->wantedMax(), $wished);
            }

            $packageCounts = [];

            foreach ($personalMix->lines as $mixLine) {
                $tierId = (int) $mixLine['option']->priceTierId;
                $packageCounts[$tierId] = $mixLine['count'];
                $counts[$tierId] = ($counts[$tierId] ?? 0) + $mixLine['count'];
            }

            $lines[] = new AllocationLine(
                userId: $demand->userId,
                requestedMin: $demand->min,
                requestedMax: $demand->max,
                allocatedQuantity: $personalMix->totalAmount(),
                shareCents: $personalMix->totalPriceCents(),
                manual: $demand->isManual(),
                packageCounts: $packageCounts,
            );
        }

        $overhang = 0.0;
        $leftoverCents = 0;

        foreach ($options as $option) {
            $count = $counts[(int) $option->priceTierId] ?? 0;

            if ($count > 0 && $count < $option->minOrderPackages) {
                $counts[(int) $option->priceTierId] = $option->minOrderPackages;
                $missing = $option->minOrderPackages - $count;
                $missing -= $this->handOutExtraPackages($lines, $demands, $option, $missing);

                if ($missing > 0) {
                    $overhang += $missing * $option->amount;
                    $leftoverCents += $missing * $option->priceCents;
                    $notes[] = sprintf('%s: Mindestbestellmenge %d — %d Packung(en) bleiben übrig und werden anteilig mitbezahlt.', $option->label, $option->minOrderPackages, $missing);
                }
            }
        }

        $mix = PackageMix::fromCounts($options, array_map(
            fn (PackageOption $option): int => $counts[(int) $option->priceTierId] ?? 0,
            $options,
        ));

        if ($mix->isEmpty() && array_sum(array_map(fn (Demand $demand): float => $demand->wantedMin(), $demands)) > self::EPSILON) {
            $notes[] = 'Keine Packungsgröße ist lieferbar.';
        }

        if (collect($lines)->contains(fn (AllocationLine $line): bool => ! $line->manual && $line->allocatedQuantity > $line->requestedMax + self::EPSILON)) {
            $notes[] = 'Nicht jede Wunschmenge passt genau in ganze Packungen — dort wird aufgerundet.';
        }

        $this->markUnfulfilled($lines);
        $this->spreadExtraCost($lines, $leftoverCents);

        return new DistributionResult($mix, $lines, $notes, $overhang);
    }

    /**
     * Whether the packages hold exactly what was wished — then the round's
     * tolerance isn't needed.
     */
    private function fitsWishes(PackageMix $mix, float $min, float $max): bool
    {
        if ($mix->isEmpty()) {
            return $min <= self::EPSILON;
        }

        return $mix->totalAmount() >= $min - self::EPSILON && $mix->totalAmount() <= $max + self::EPSILON;
    }

    /**
     * An exact wish becomes a range of the round's tolerance around it, in
     * whole portions — never below one portion or the wish's lower end.
     * Ranges, amounts set by hand and wishes for exactly this amount stay as
     * they are.
     */
    private function widen(Demand $demand, float $tolerance, ?float $portionSize): Demand
    {
        if (! $demand->movesWithin($tolerance)) {
            return $demand;
        }

        $step = $portionSize !== null && $portionSize > 0 ? $portionSize : null;
        [$min, $max] = $demand->rangeWithin($tolerance);

        if ($step !== null) {
            $min = max($step, ceil(($min - self::EPSILON) / $step) * $step);
            $max = floor(($max + self::EPSILON) / $step) * $step;
        }

        return new Demand(
            userId: $demand->userId,
            min: round(min($min, $demand->min), 3),
            max: round(max($max, $demand->max), 3),
            preferredTierId: $demand->preferredTierId,
        );
    }

    /**
     * Hands packages a minimum order adds to people whose wish still has room
     * for them, whoever has the most room first. Amounts set by hand and
     * other preferred sizes stay as they are.
     *
     * @param  array<int, AllocationLine>  $lines  In the order of the demands.
     * @param  array<int, Demand>  $demands
     * @return int How many of the packages found somebody.
     */
    private function handOutExtraPackages(array $lines, array $demands, PackageOption $option, int $packages): int
    {
        $tierId = (int) $option->priceTierId;
        $handedOut = 0;

        while ($handedOut < $packages) {
            $best = null;
            $bestRoom = 0.0;

            foreach ($demands as $i => $demand) {
                $room = $demand->wantedMax() - $lines[$i]->allocatedQuantity;
                $fits = ! $demand->isManual()
                    && ($demand->preferredTierId === null || $demand->preferredTierId === $option->priceTierId)
                    && $room + self::EPSILON >= $option->amount;

                if ($fits && $room > $bestRoom) {
                    $best = $i;
                    $bestRoom = $room;
                }
            }

            if ($best === null) {
                break;
            }

            $lines[$best]->allocatedQuantity += $option->amount;
            $lines[$best]->shareCents += $option->priceCents;
            $lines[$best]->packageCounts[$tierId] = ($lines[$best]->packageCounts[$tierId] ?? 0) + 1;
            $handedOut++;
        }

        return $handedOut;
    }

    /**
     * Whole packages of the preferred size, if it can be delivered and meets
     * the wish — a 2 kg bag for "0,25 to 0,5 kg" doesn't. Minimum orders
     * apply to the whole order, not to a single person.
     *
     * @param  array<int, PackageOption>  $options
     * @param  array<int, string>  $notes
     * @return array<int, PackageOption>
     */
    private function optionsFor(Demand $demand, array $options, float $tolerance, array &$notes): array
    {
        $options = array_map(fn (PackageOption $option): PackageOption => $option->withoutMinimumOrder(), $options);

        if ($demand->preferredTierId === null) {
            return $options;
        }

        $preferred = array_values(array_filter(
            $options,
            fn (PackageOption $option): bool => $option->priceTierId === $demand->preferredTierId && $option->available,
        ));

        if ($preferred !== [] && ! $demand->isMetBy($preferred[0]->amount, $tolerance)) {
            $notes[] = sprintf('%s passt nicht zu jeder gewünschten Menge — dort gibt es die passende Größe.', $preferred[0]->label);

            return $options;
        }

        return $preferred !== [] ? $preferred : $options;
    }

    /**
     * Everybody gets their minimum; the rest is spread in proportion to the
     * remaining flexibility, snapped to the step.
     *
     * @param  array<int, AllocationLine>  $lines
     */
    private function fillUpToTarget(array $lines, float $target, float $sumMin, float $step): void
    {
        $slack = [];
        $totalSlack = 0.0;

        foreach ($lines as $i => $line) {
            $line->allocatedQuantity = $line->requestedMin;
            $slack[$i] = max(0.0, $line->requestedMax - $line->requestedMin);
            $totalSlack += $slack[$i];
        }

        $remaining = $target - $sumMin;

        if ($remaining <= self::EPSILON || $totalSlack <= self::EPSILON) {
            return;
        }

        foreach ($lines as $i => $line) {
            if ($slack[$i] <= 0.0) {
                continue;
            }

            $proportional = min($slack[$i], ($slack[$i] / $totalSlack) * min($remaining, $totalSlack));
            $snapped = min(floor(($proportional + self::EPSILON) / $step) * $step, $slack[$i]);
            $line->allocatedQuantity += $snapped;
            $slack[$i] -= $snapped;
        }

        $remaining = $target - array_sum(array_map(fn (AllocationLine $line): float => $line->allocatedQuantity, $lines));

        while ($remaining > self::EPSILON) {
            $bestIndex = null;
            $bestSlack = 0.0;

            foreach ($lines as $i => $line) {
                if ($slack[$i] >= min($step, $remaining) - self::EPSILON && $slack[$i] > $bestSlack) {
                    $bestIndex = $i;
                    $bestSlack = $slack[$i];
                }
            }

            if ($bestIndex === null) {
                break;
            }

            $portion = min($step, $remaining, $slack[$bestIndex]);
            $lines[$bestIndex]->allocatedQuantity += $portion;
            $slack[$bestIndex] -= $portion;
            $remaining -= $portion;
        }
    }

    /**
     * Less than the minimum wishes: everybody is cut in proportion to their
     * minimum, snapped to the step.
     *
     * @param  array<int, AllocationLine>  $lines
     */
    private function shrinkToTarget(array $lines, float $target, float $sumMin, float $step): void
    {
        $factor = $sumMin > 0 ? $target / $sumMin : 0.0;

        foreach ($lines as $line) {
            $line->allocatedQuantity = floor(($line->requestedMin * $factor + self::EPSILON) / $step) * $step;
        }

        $remaining = $target - array_sum(array_map(fn (AllocationLine $line): float => $line->allocatedQuantity, $lines));

        while ($remaining > self::EPSILON) {
            $bestIndex = null;
            $bestShortfall = 0.0;

            foreach ($lines as $i => $line) {
                $shortfall = $line->requestedMin - $line->allocatedQuantity;
                if ($shortfall > $bestShortfall + self::EPSILON) {
                    $bestIndex = $i;
                    $bestShortfall = $shortfall;
                }
            }

            if ($bestIndex === null) {
                break;
            }

            $portion = min($step, $remaining, $bestShortfall);
            $lines[$bestIndex]->allocatedQuantity += $portion;
            $remaining -= $portion;
        }
    }

    /**
     * @param  array<int, AllocationLine>  $lines
     */
    private function markUnfulfilled(array $lines): void
    {
        foreach ($lines as $line) {
            $line->allocatedQuantity = round($line->allocatedQuantity, 3);
            $line->unfulfilled = $line->allocatedQuantity < $line->requestedMin - self::EPSILON
                || $line->allocatedQuantity > $line->requestedMax + self::EPSILON;
        }
    }

    /**
     * Splits the total price in proportion to the allocated quantities,
     * exact to the cent.
     *
     * @param  array<int, AllocationLine>  $lines
     */
    private function assignShares(array $lines, int $totalPriceCents): void
    {
        foreach ($lines as $line) {
            $line->shareCents = 0;
        }

        $receivers = array_values(array_filter($lines, fn (AllocationLine $line): bool => $line->allocatedQuantity > self::EPSILON));

        if ($receivers === []) {
            return;
        }

        $shares = Money::splitProportionally($totalPriceCents, array_map(fn (AllocationLine $line): float => $line->allocatedQuantity, $receivers));

        foreach ($receivers as $i => $line) {
            $line->shareCents = $shares[$i];
        }
    }

    /**
     * Packages nobody asked for are paid in proportion to the shares.
     *
     * @param  array<int, AllocationLine>  $lines
     */
    private function spreadExtraCost(array $lines, int $extraCents): void
    {
        $receivers = array_values(array_filter($lines, fn (AllocationLine $line): bool => $line->shareCents > 0));

        if ($extraCents <= 0 || $receivers === []) {
            return;
        }

        $extras = Money::splitProportionally($extraCents, array_map(fn (AllocationLine $line): int => $line->shareCents, $receivers));

        foreach ($receivers as $i => $line) {
            $line->shareCents += $extras[$i];
        }
    }
}
