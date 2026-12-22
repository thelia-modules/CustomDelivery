<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace CustomDelivery\Tests\Integration;

use CustomDelivery\CustomDelivery;
use CustomDelivery\Model\CustomDeliverySlice;
use CustomDelivery\Model\CustomDeliverySliceQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\Area;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Country;
use Thelia\Model\CountryArea;
use Thelia\Model\TaxRuleCountry;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;

/**
 * What the buyer pays for a 10.00 slice, in a shop whose delivery tax rule is at 20 %,
 * depending on the tax rule chosen on the configuration page of the module.
 */
final class ConfigurationScreenTest extends WebIntegrationTestCase
{
    private const URL = '/admin/module/CustomDelivery';
    private const TAX_FIELD = 'customdelivery-configuration-form[tax]';

    private FixtureFactory $factory;

    private Country $country;

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->country = $this->factory->country();

        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->getService('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event) use ($admin): void {
                $session = $event->getRequest()->getSession();
                $session->start();
                $session->set('thelia.admin_user', $admin);
            },
            200,
        );

        $area = (new Area())->setName('Custom delivery tax test');
        $area->save();
        (new CountryArea())->setAreaId($area->getId())->setCountryId($this->country->getId())->save();

        CustomDeliverySliceQuery::create()->deleteAll();
        (new CustomDeliverySlice())
            ->setAreaId($area->getId())
            ->setPrice(10)
            ->setPriceMax(100000)
            ->setWeightMax(1000)
            ->save();

        ConfigQuery::write('taxrule_id_delivery_module', (string) $this->taxRuleAt('20'));
    }

    #[Test]
    public function theNoTaxesOptionLeavesThePostageUntaxed(): void
    {
        $page = $this->configurationPage();
        $noTaxes = $this->taxOptions($page)->reduce(
            static fn (Crawler $option): bool => \in_array(trim($option->text()), ['No taxes', 'Pas de taxe'], true),
        );
        self::assertCount(1, $noTaxes);

        $this->save($page, (string) $noTaxes->attr('value'));

        $this->assertPostage(10.0, 0.0);
        // Order edition and quotes ask for the tax without naming a rule.
        $quoted = (new CustomDelivery())->buildOrderPostage(10.0, $this->country, 'en_US');
        self::assertEqualsWithDelta(10.0, (float) $quoted->getAmount(), 0.001);

        // Saving the page again keeps the choice.
        $this->save($this->configurationPage());
        $this->assertPostage(10.0, 0.0);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function valuesOfAShopThatChoseNoRule(): iterable
    {
        yield 'never saved' => [null];
        yield 'saved empty' => [''];
        yield 'saved as zero' => ['0'];
    }

    #[Test]
    #[DataProvider('valuesOfAShopThatChoseNoRule')]
    public function aShopThatChoseNoRuleKeepsPayingTheDeliveryTaxRule(?string $stored): void
    {
        if (null !== $stored) {
            ConfigQuery::write(CustomDelivery::CONFIG_TAX_RULE_ID, $stored);
        }

        $this->assertPostage(12.0, 2.0);

        $this->save($this->configurationPage());
        $this->assertPostage(12.0, 2.0);
    }

    #[Test]
    public function aChosenTaxRuleApplies(): void
    {
        // Created before the page is read, so that the list offers it.
        $taxRule = (string) $this->taxRuleAt('5.5');

        $this->save($this->configurationPage(), $taxRule);

        $this->assertPostage(10.55, 0.55);
        // Order edition and quotes ask for the tax without naming a rule.
        $quoted = (new CustomDelivery())->buildOrderPostage(10.0, $this->country, 'en_US');
        self::assertEqualsWithDelta(10.55, (float) $quoted->getAmount(), 0.001);
        self::assertEqualsWithDelta(0.55, (float) $quoted->getAmountTax(), 0.001);
    }

    #[Test]
    public function theCardTitleHasNoTrailingPeriod(): void
    {
        $titles = $this->configurationPage()->filter('.card-header')->each(
            static fn (Crawler $header): string => trim($header->text()),
        );

        self::assertContains('Configuration', $titles);
    }

    private function taxRuleAt(string $percent): int
    {
        $tax = $this->factory->tax(['requirements' => ['percent' => $percent]]);
        $taxRule = $this->factory->taxRule(['isDefault' => false]);
        (new TaxRuleCountry())
            ->setTaxRuleId($taxRule->getId())
            ->setTaxId($tax->getId())
            ->setCountryId($this->country->getId())
            ->setPosition(1)
            ->save();

        return $taxRule->getId();
    }

    private function configurationPage(): Crawler
    {
        $page = $this->client->request('GET', self::URL);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return $page;
    }

    private function taxOptions(Crawler $page): Crawler
    {
        return $page->filter('select[name="'.self::TAX_FIELD.'"] option');
    }

    private function save(Crawler $page, ?string $tax = null): void
    {
        $form = $page->filter('#vpg-save')->form();

        if (null !== $tax) {
            $form[self::TAX_FIELD] = $tax;
        }

        $this->client->submit($form);
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
    }

    private function assertPostage(float $amount, float $tax): void
    {
        $request = Request::create('http://localhost');
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);
        $requestStack = $this->getService('request_stack');
        $requestStack->push($request);

        try {
            $session->setSessionCart($this->factory->cart());

            $module = new CustomDelivery();
            $module->setRequest($request);
            $module->setDispatcher($this->getService('event_dispatcher'));

            $postage = $module->getPostage($this->country);
        } finally {
            $requestStack->pop();
        }

        self::assertEqualsWithDelta($amount, (float) $postage->getAmount(), 0.001);
        self::assertEqualsWithDelta($tax, (float) $postage->getAmountTax(), 0.001);
    }
}
