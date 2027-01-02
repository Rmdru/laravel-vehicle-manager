<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use App\Ai\ApiKeys;
use App\Models\FuelAdvice;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Providers\Tools\WebFetch;
use Laravel\Ai\Providers\Tools\WebSearch;

/**
 * Turns the calculated facts into advice on when and where to refuel. The
 * numbers come from the facts; the web (Google Search, or the pages it is
 * given) only adds what is coming up.
 */
class FuelAdvisor implements Agent, HasStructuredOutput, HasTools
{
    use Promptable;

    /** What to look up on the web. */
    private const NEWS = 'what the prices do not show yet: announced changes of excise duties or VAT, announced '
        .'official maximum prices (Belgium and Luxembourg publish them in advance), the recent trend of crude oil '
        .'prices, and holidays or events in the coming days that push the prices up';

    /** What each verdict of FuelAdvice::VERDICTS means. */
    private const VERDICTS = [
        'refuel_now' => 'refuel today or tomorrow.',
        'wait' => 'wait until about the verdict_date, as the prices are going down.',
        'anytime' => 'no moment stands out.',
        'not_worth_it' => 'the detour to this country costs more than it saves.',
        'only_if_there' => 'only refuel there when the driver happens to be there.',
    ];

    /**
     * @param  string  $home  The country the vehicle is registered in.
     * @param  array<int, string>  $abroad  The countries worth the detour from where the driver lives.
     * @param  array<int, string>  $sources  Pages to read for news.
     * @param  string|null  $key  The API key to use, one of those configured; null for the configured one.
     * @param  bool  $oldFuel  The E10 in the tank is getting old: the detour is no objection.
     * @param  bool  $superPlus  The next refueling is the one in four with Super Plus.
     * @param  array<int, string>  $all  Every country with prices: each gets an advice of its own.
     */
    public function __construct(
        private readonly string $language,
        private readonly string $home,
        private readonly array $abroad = [],
        private readonly bool $search = false,
        private readonly array $sources = [],
        private readonly ?string $key = null,
        private readonly bool $oldFuel = false,
        private readonly bool $superPlus = false,
        private readonly array $all = [],
    ) {
        //
    }

    /**
     * With a key of its own, a provider of its own: the keys are tried one by
     * one, see FuelAdviceService.
     */
    public function provider(): Provider|string
    {
        return ApiKeys::provider(config('fuel_advice.provider'), $this->key);
    }

    public function model(): string
    {
        return config('fuel_advice.model');
    }

    public function timeout(): int
    {
        return config('fuel_advice.timeout');
    }

    public function instructions(): string
    {
        $web = match (true) {
            $this->search => 'Use Google Search, once or twice, for '.self::NEWS.'. Only mention what you actually found and what matters for the coming two weeks.',
            $this->sources !== [] => 'Read the pages listed with the facts for '.self::NEWS.'. Only mention what you actually found and what matters for the coming two weeks.',
            default => 'You cannot look anything up: base the advice on the facts alone and do not guess at news.',
        };

        $abroad = $this->abroad === []
            ? 'Refueling abroad is not worth the detour for this driver (or where the driver lives is unknown): recommend '
                .'the home country. You may mention a cheaper country only '
                .'conditionally, as in "if you happen to be in <country>, refueling there is cheaper". driver_location is '
                .'where the driver lives; where the driver is now is never known, so never say or suggest that the driver '
                .'is in a country now.'
            : 'Refueling in '.implode(' or ', $this->abroad).' is worth the detour from where the driver lives: the net '
                .'savings (the savings on a full tank minus the fuel to get there and back) are positive. Weigh those net '
                .'savings against the trouble of the trip; small net savings are not worth a special trip.';

        $oldFuel = 'old_fuel is true: the E10 in the tank is getting old, so the vehicle is hardly driven. Recommend '
            .'refueling soon, so that the fuel does not get older.';

        $abroad = match (true) {
            $this->oldFuel && $this->abroad !== [] => $oldFuel.' A drive does the vehicle good, so the first '
                .'free_km_one_way_for_old_fuel kilometers each way do not count as detour costs: the detour costs and the '
                .'net savings in the facts already leave them out. Refueling in '.implode(' or ', $this->abroad).' is '
                .'therefore worth the trip. The trip itself is no objection up to that distance, and say that the drive '
                .'does the vehicle good; beyond it, weigh the net savings against the trouble of the trip as usual. Of '
                .'several countries, prefer the one with the highest net savings, not simply the cheapest fuel.',
            $this->oldFuel => $oldFuel.' '.$abroad,
            default => $abroad,
        };

        // Only when due: told it is not, the model writes about it all the same.
        $superPlus = $this->superPlus
            ? 'The next refueling has to be Super Plus (the owner fills up with it once every four refuelings, to keep '
                .'the engine clean); the prices in the facts are already those of Super Plus. Say so in the advice.'
            : '';

        $verdicts = implode("\n", array_map(fn (string $verdict) => '- '.$verdict.': '.self::VERDICTS[$verdict], FuelAdvice::VERDICTS));

        return <<<TEXT
            You advise the driver of a vehicle on when and where to refuel, to pay as little as possible.

            You get the facts as JSON: the expected date of the next refueling and the fuel prices per country, with
            their trend. Every number in the advice comes from the facts; never calculate or invent other prices or
            distances. Prices are in euro per liter. The home country is {$this->home}, where the vehicle is
            registered. The estimated tank percentage is an estimate: do not call the tank (nearly) empty above 25%.

            {$abroad}

            {$superPlus}

            own_gas_stations are the gas stations the driver refuels at, with how much less (negative) or more the
            driver paid there on average than the average price of the country that day. When one is clearly cheaper
            than average, recommend it by name in the advice of its country.

            cheapest_gas_stations of a country are the gas stations with the lowest price today, by their own prices,
            near the home of the driver (for the home country) or near the crossing of the border nearest to the
            driver (for another country), with their distance from there. In the advice of a country that has them,
            unless it is not worth the detour, name the cheapest one or two with their price and distance; a gas station you name is
            always one of this list or of own_gas_stations, never another one. A price_served is the price with
            service by an attendant, the price itself that of self service.

            {$web}

            What to do in each country is already decided by fixed rules: its verdict, with what it is because of
            (verdict_because) and the day (verdict_date). Explain it, never contradict it or advise another moment;
            news may be added as something to keep in mind. A verdict is one of:
            {$verdicts}

            Fill in as country the one you recommend to refuel in; the summary is about that country alone,
            names it, and says when to refuel there.
            Under countries, give every country of the facts its own advice, also the ones you do not recommend: what
            to do there, how its prices move, and how it compares with the home country.

            Write everything in {$this->language}, plainly, to the driver. Never use the field names or values of the
            facts as such (like old_fuel, worth_the_detour or netherlands): say what they mean in words. The summary is one sentence of at
            most 110 characters. The advice of a country is short Markdown of at most 80 words: a paragraph or two or
            some bullets, no headings, no tables, and no links; one or two sentences are enough for a country that is
            not worth the detour. Give each country one to three reasons of one short sentence each. The confidence is low when the facts
            are thin or the prices move without a clear trend.
            TEXT;
    }

    public function tools(): iterable
    {
        return array_values(array_filter([
            $this->search ? new WebSearch : null,
            $this->sources !== [] ? new WebFetch : null,
        ]));
    }

    /**
     * Only the countries to recommend refueling in: the home country, and the
     * ones worth the detour. The others only get an advice of their own.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'country' => $schema->string()->enum($this->countries())->description('The recommended country.')->required(),
            'confidence' => $schema->string()->enum(FuelAdvice::CONFIDENCES)->required(),
            'summary' => $schema->string()->required(),
            'countries' => $schema->array()->items($schema->object([
                'country' => $schema->string()->enum($this->all ?: $this->countries())->required(),
                'advice' => $schema->string()->description('Markdown.')->required(),
                'reasons' => $schema->array()->items($schema->string())->required(),
            ]))->required(),
        ];
    }

    /**
     * @return list<string> The countries that can be recommended.
     */
    public function countries(): array
    {
        return [$this->home, ...$this->abroad];
    }

    /**
     * The facts, and the pages to read: URL context only reads the pages that
     * are named in the prompt itself.
     *
     * @param  array<string, mixed>  $facts
     */
    public function question(array $facts): string
    {
        $question = "Facts:\n".json_encode($facts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($this->sources !== []) {
            $question .= "\n\nPages to read for ".self::NEWS.":\n- ".implode("\n- ", $this->sources);
        }

        return $question;
    }
}
