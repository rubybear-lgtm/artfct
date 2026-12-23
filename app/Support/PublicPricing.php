<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Public prices and Free-plan limits for HTML, markdown, JSON-LD and llms
 * copy. Amounts match BillingController checkout labels and StripeSetupCommand
 * cents. Free limits are only the ones QuotaService, DailyPublishLimiter,
 * MemberCap and the Worker assert_can_add gate actually enforce.
 */
final class PublicPricing
{
    public const PRO_MONTHLY = '$5/month';

    public const PRO_YEARLY = '$50/year';

    public const TEAM_MONTHLY = '$49/month';

    public const TEAM_YEARLY = '$490/year';

    public const YEARLY_SAVINGS = '2 months free';

    /**
     * @return list<array{name: string, price: string, priceCurrency: string, description: string}>
     */
    public static function softwareOffers(): array
    {
        return [
            [
                'name' => 'Free',
                'price' => '0',
                'priceCurrency' => 'USD',
                'description' => self::freePlanSummary(),
            ],
            [
                'name' => 'Pro monthly',
                'price' => '5',
                'priceCurrency' => 'USD',
                'description' => 'Pro, billed monthly. '.self::PRO_MONTHLY.'.',
            ],
            [
                'name' => 'Pro yearly',
                'price' => '50',
                'priceCurrency' => 'USD',
                'description' => 'Pro, billed yearly ('.self::YEARLY_SAVINGS.'). '.self::PRO_YEARLY.'.',
            ],
            [
                'name' => 'Team monthly',
                'price' => '49',
                'priceCurrency' => 'USD',
                'description' => 'Team for up to 10 people, bots free, billed monthly. '.self::TEAM_MONTHLY.'.',
            ],
            [
                'name' => 'Team yearly',
                'price' => '490',
                'priceCurrency' => 'USD',
                'description' => 'Team for up to 10 people, bots free, billed yearly ('.self::YEARLY_SAVINGS.'). '.self::TEAM_YEARLY.'.',
            ],
        ];
    }

    /**
     * Schema.org Offer nodes for SoftwareApplication JSON-LD.
     *
     * @return list<array{'@type': 'Offer', name: string, price: string, priceCurrency: string, description: string}>
     */
    public static function schemaOffers(): array
    {
        return array_map(
            fn (array $offer): array => [
                '@type' => 'Offer',
                'name' => $offer['name'],
                'price' => $offer['price'],
                'priceCurrency' => $offer['priceCurrency'],
                'description' => $offer['description'],
            ],
            self::softwareOffers(),
        );
    }

    public static function freePlanSummary(): string
    {
        $artifacts = (int) config('billing.plans.free.artifacts_per_month');
        $storageMiB = (int) ((int) config('billing.plans.free.storage_bytes') / (1024 * 1024));
        $bundleMiB = (int) ((int) config('billing.plans.free.bundle_size_ceiling_bytes') / (1024 * 1024));
        $perUser = (int) config('billing.plans.free.daily_publish.per_user');
        $perWorkspace = (int) config('billing.plans.free.daily_publish.per_workspace');
        $members = (int) config('billing.human_member_caps.free');

        return "{$members} person, {$artifacts} artifacts per month, {$storageMiB} MiB storage, {$bundleMiB} MiB max per publish, {$perUser} publishes per day from the web app and connected AI tools ({$perWorkspace} per workspace)";
    }

    public static function freePlanSentence(): string
    {
        return 'Free plan limits: '.self::freePlanSummary().'.';
    }

    /**
     * Markdown Pricing section for the homepage Accept: text/markdown response.
     *
     * @return list<string>
     */
    public static function markdownSection(): array
    {
        return [
            '## Pricing',
            '',
            '- **Free** — $0. '.self::freePlanSentence(),
            '- **Pro** — '.self::PRO_MONTHLY.' or '.self::PRO_YEARLY.' ('.self::YEARLY_SAVINGS.'). One person.',
            '- **Team** — '.self::TEAM_MONTHLY.' or '.self::TEAM_YEARLY.' for up to 10 people, bots free ('.self::YEARLY_SAVINGS.' on yearly).',
            '- **Business** — contact support@artfct.dev for more than 10 people.',
            '',
            'Pro and Team include a '.(int) config('billing.trial_days').'-day free trial with no card required.',
        ];
    }
}
