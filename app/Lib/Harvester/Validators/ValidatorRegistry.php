<?php
namespace App\Lib\Harvester\Validators;

final class ValidatorRegistry
{
    /**
     * @param ?string $defaultRegion the search's country (ISO2)
     * @param list<string> $elsewhere countries the page's own signals name (PhoneValidator)
     * @param list<string> $also the search's other countries, a search of several (PhoneValidator)
     */
    public function resolve(?string $spec, ?string $defaultRegion = null, array $elsewhere = [], array $also = []): ?Validator
    {
        if ($spec === null || $spec === '') {
            return null;
        }
        [$id, $arg] = array_pad(explode(':', $spec, 2), 2, null);
        return match ($id) {
            // One path for every country: a code in the spec (phone:XX) names the search's country.
            'phone' => new PhoneValidator(preg_match('/^[A-Za-z]{2}$/', (string) $arg) === 1 ? (string) $arg : $defaultRegion, $elsewhere, $also),
            'geo'   => new GeoValidator((string) $arg),
            'url'   => new UrlValidator(),
            'email' => new EmailValidator(),
            'price' => new PriceValidator(),
            'date'  => new DateValidator(),
            default => null,
        };
    }
}
