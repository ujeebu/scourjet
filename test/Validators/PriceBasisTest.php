<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Validators\{EntityCount, PriceBasis};
use PHPUnit\Framework\TestCase;

/** A price's basis (one-time or recurring) and a count of other entities taken for a name, in the languages the vocabulary holds. */
final class PriceBasisTest extends TestCase
{
    public function test_a_price_written_with_a_recurrence_recurs_in_any_language(): void
    {
        foreach (['£44.50/mth' => 'month', '£45 / month' => 'month', '44.50 a month' => 'month', '39,99 € par mois' => 'month', '29,90 €/Monat' => 'month',
            '25 € al mes' => 'month', '月額5,500円' => 'month', '٢٠٠ درهم شهريا' => 'month', '$12 per week' => 'week', '1 200 €/an' => 'year', '$99/yr' => 'year'] as $written => $period) {
            $this->assertSame($period, PriceBasis::recurring($written), $written);
        }
        foreach (['£959.99', '$1,099.99', '1.250 €', '€120 per night', '$25/hr', 'Apple iPhone 17 Pro', '5 000 ¥'] as $oneTime) {
            $this->assertNull(PriceBasis::recurring($oneTime), "$oneTime is no instalment (a rate per night or hour is not here)");
        }
    }

    public function test_a_price_paid_in_parts_is_an_instalment_in_any_language_and_any_digits(): void
    {
        foreach (['$45.79 x 24', '24 x 45,79 €', '24x $45.79', '12x de R$ 99,90', 'payez en 3 fois 333,33 €', '12 cuotas de $10.000', '36 Monatsraten à 29,99 €',
            '12回払い 5,500円', '٢٤ x ٤٥٫٧٩ $'] as $written) {
            $this->assertSame('instalment', PriceBasis::recurring($written), $written);
        }
        $this->assertFalse(PriceBasis::asks('iPhone 17 Pro x 2 prices', 'price'), 'a mark with a count is never a request\'s word');
        $this->assertTrue(PriceBasis::asks('Phones sold in instalments', 'price'));
    }

    public function test_an_amount_read_alone_that_the_page_shows_only_with_a_recurrence_recurs(): void
    {
        // The tool evaluation's Verizon page (2026-11-16): the reader gave "30.55"; the page writes "Starts at $30.55/mo for 36 months".
        $page = "Apple iPhone 17 Pro<br>Starts at \$30.55/mo<br>for 36 months, 0% APR | Retail Price : \$1099.99 or \$30.55/mo";
        $this->assertSame(['period' => 'month', 'written' => 'Starts at $30.55/mo'], PriceBasis::onPage('30.55', $page));
        $this->assertNull(PriceBasis::onPage('1099.99', $page), 'the retail price is written plainly: the next amount\'s mark is not its own');
        $this->assertNull(PriceBasis::onPage('1,099.99', 'Price $1,099.99 New'));
        $this->assertNull(PriceBasis::onPage('49.99', 'Was $49.99, now $49.99/mo with a plan'), 'written once as a one-time price: it may be one');
        $this->assertSame('instalment', PriceBasis::onPage('45.79', 'Pay 24 x $45.79 interest-free')['period'] ?? null);
        $this->assertStringContainsString('$45.79 x 24', PriceBasis::onPage('45.79', 'Only $45.79 x 24 months')['written'] ?? '');
        // A comparison page (pricerunner, probe batch 1): the instalment words before the next amount are that amount's, not this one's.
        $card = 'Apple iPhone 17 Pro, 256GB Silver3.9iOS£959.99Or 3 payments of £319.99Or 3 payments of £319.99/mo.¹9+ stores';
        $this->assertNull(PriceBasis::onPage('959.99', $card));
        $this->assertSame('instalment', PriceBasis::onPage('319.99', $card)['period'] ?? null);
        $this->assertSame('month', PriceBasis::onPage('1.099,00', 'Ab 1.099,00 € monatlich')['period'] ?? null, 'a grouped amount in another locale');
        $this->assertNull(PriceBasis::onPage('30.55', 'nothing of the kind here'));
    }

    public function test_a_request_or_a_column_that_asks_for_a_recurring_price_keeps_it(): void
    {
        $this->assertFalse(PriceBasis::asks('Collect prices of the iPhone 17 Pro 256 GB from major US and UK retailers, including retailer name, price, currency, and product link', 'price'));
        foreach (['Apartments for rent in Lisbon with price', 'SIM-only plans with monthly price', 'Appartements à louer à Lyon avec loyer', 'Gyms in Madrid with membership price',
            'Software engineering jobs with salary', '東京の賃貸マンション 家賃'] as $asks) {
            $this->assertTrue(PriceBasis::asks($asks, 'price'), $asks);
        }
        $this->assertTrue(PriceBasis::asks('Phones in the UK', 'monthly_price'), 'the column names the period');
    }

    public function test_a_column_named_for_pay_asks_for_a_recurring_amount_in_any_language(): void
    {
        // Pay for work recurs by nature (a year, a month, an hour), whatever the drafter names its column.
        $request = "Find remote PHP jobs that require or prefer a master's degree";
        foreach (['compensation', 'total_compensation', 'pay', 'base_pay', 'pay_range', 'remuneration', 'earnings', 'income', 'stipend', 'hourly_rate', 'pay_rate',
            'rémunération', 'salaire_annuel', 'taux_horaire', 'revenu', 'remuneración', 'compensación', 'ingresos', 'sueldo_bruto', 'tarifa_por_hora',
            'vergütung', 'verguetung', 'stundenlohn', 'jahresgehalt', 'einkommen', 'retribuzione', 'compenso', 'tariffa_oraria', 'remuneração', 'rendimento',
            'الراتب', 'الأجر', 'أجر', 'مكافأة', '報酬', '時給', '年俸', '給料'] as $column) {
            $this->assertTrue(PriceBasis::asks($request, $column), $column);
        }
        // Only as a column's name: in a request "pay" is a verb too, and a plain price column stays one.
        $this->assertFalse(PriceBasis::asks('Where to pay the least for an iPhone 17 Pro 256 GB', 'price'));
        foreach (['price', 'paypal_link', 'payment_method', 'ticket_price', 'retail_price'] as $column) {
            $this->assertFalse(PriceBasis::asks('Collect prices of the iPhone 17 Pro 256 GB from major US and UK retailers', $column), $column);
        }
    }

    public function test_a_count_of_other_entities_is_no_name(): void
    {
        foreach (['9+ stores', '8 stores', 'Available from 2 retailers', '12 offres', '3 Händler', '8店舗', '٣ متاجر'] as $count) {
            $this->assertTrue(EntityCount::is($count), $count);
        }
        foreach (['Three', 'EE', '7-Eleven', '99 Cents Only Stores', 'Store 24', 'Currys', '3 Store', 'Mobile Mart'] as $name) {
            $this->assertFalse(EntityCount::is($name), "$name is a name");
        }
        $this->assertTrue(EntityCount::countColumn('number_of_stores'));
        $this->assertTrue(EntityCount::countColumn('store_count'));
        $this->assertFalse(EntityCount::countColumn('retailer'));
    }
}
