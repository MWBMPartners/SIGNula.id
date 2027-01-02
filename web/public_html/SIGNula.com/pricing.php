<?php
/**
 * ============================================================================
 * 💰 SIGNula Pricing Page
 * ============================================================================
 * Pricing tiers with monthly/annual toggle
 *
 * @package    SIGNula
 * @subpackage Marketing
 * @version    2.0.0
 * ============================================================================
 */

// Page configuration
$pageTitle = 'Pricing - SIGNula Universal Authentication System';
$metaDescription = 'SIGNula plans and prices. There is a free plan.';
$currentPage = 'pricing';
$ogImage = '/assets/images/og-pricing.png';

// Include header component
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-header.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'payments' . DIRECTORY_SEPARATOR . 'CheckoutTerms.php';
require_once SIGNULA_ROOT . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'billing' . DIRECTORY_SEPARATOR . 'Entitlements.php';

// Prices come from the plans, so this page cannot disagree with the checkout
// Custom plans are not sold here
$plans = array_column(array_filter(PaymentManager::getTiers(false), static fn (array $t): bool => !(int) $t['isCustom']), null, 'tierSlug');
$priceBlock = static function (string $slug) use ($plans): void {
    $plan = $plans[$slug] ?? null;
    if ($plan === null) {
        echo '<div class="pricing-price"><span style="font-size: 1.5rem;">Ask us</span></div>';
        return;
    }
    $currency = strtoupper((string) $plan['currency']);
    $monthly = (float) $plan['monthlyPrice'];
    $yearly = (float) $plan['yearlyPrice'];
    $money = static fn (float $amount): string => htmlspecialchars(CheckoutTerms::money($amount, $currency));
    $note = static fn (float $amount): string => htmlspecialchars(Vat::note($amount, $currency));
    echo '<div class="pricing-price">'
        . '<span class="monthly-price">' . $money($monthly) . '</span>'
        . '<span class="annual-price" style="display: none;">' . $money(round($yearly / 12, 2)) . '</span>'
        . '<span>/month</span></div>'
        . '<p class="text-secondary mb-1 monthly-info"><small>' . $note($monthly) . '</small></p>'
        . '<p class="text-secondary mb-1 annual-savings" style="display: none;"><small>' . $money($yearly) . '/year '
        . $note($yearly)
        . ($monthly * 12 > $yearly ? ' (save ' . $money($monthly * 12 - $yearly) . ')' : '') . '</small></p>';
};
?>

<!-- ========================================================================
     HERO SECTION
     ======================================================================== -->
<section class="hero-section">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-lg-10 text-center">
                <h1 class="hero-title">Simple, Transparent Pricing</h1>
                <p class="hero-subtitle">
                    Choose the plan that fits your needs.
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ========================================================================
     PRICING SECTION
     ======================================================================== -->
<section class="section-padding">
    <div class="container">
        <!-- Billing Toggle -->
        <div class="row mb-5">
            <div class="col-12 text-center">
                <div class="d-inline-flex align-items-center bg-light rounded-pill p-2">
                    <button class="btn btn-sm px-4 py-2 rounded-pill billing-toggle active" data-billing="monthly">
                        Monthly
                    </button>
                    <button class="btn btn-sm px-4 py-2 rounded-pill billing-toggle" data-billing="annual">
                        Annual
                    </button>
                </div>
            </div>
        </div>

        <!-- Pricing cards: the plans on sale, with what is enforced for each -->
        <div class="row g-3 align-items-stretch justify-content-center">
            <?php foreach ($plans as $slug => $plan):
                if ($slug === 'enterprise') {
                    continue;
                }
                $free = (float) $plan['monthlyPrice'] <= 0 && (float) $plan['yearlyPrice'] <= 0; ?>
                <div class="col-xl col-lg-4 col-md-6">
                    <div class="pricing-card h-100 d-flex flex-column<?php echo !empty($plan['badge']) ? ' featured' : ''; ?>">
                        <div class="text-center">
                            <?php if (!empty($plan['badge'])): ?>
                                <span class="pricing-badge"><?php echo htmlspecialchars($plan['badge']); ?></span>
                            <?php endif; ?>
                            <h3 class="pricing-title"><?php echo htmlspecialchars($plan['tierName']); ?></h3>
                            <?php $priceBlock($slug); ?>
                        </div>
                        <ul class="pricing-features flex-grow-1">
                            <?php foreach (Entitlements::words((int) $plan['tierID']) as $line): ?>
                                <li><i class="fas fa-check"></i> <?php echo htmlspecialchars($line); ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <div class="text-center mt-4">
                            <a href="https://signula.id/register<?php echo $free ? '' : '?plan=' . urlencode($slug); ?>"
                               class="btn <?php echo $free ? 'btn-outline-primary' : 'btn-primary'; ?> w-100">
                                <?php echo $free ? 'Get Started Free' : 'Choose ' . htmlspecialchars($plan['tierName']); ?>
                            </a>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="col-xl col-lg-4 col-md-6">
                <div class="pricing-card h-100 d-flex flex-column">
                    <div class="text-center">
                        <h3 class="pricing-title">Enterprise</h3>
                        <div class="pricing-price"><span style="font-size: 1.5rem;">Contact us</span></div>
                        <p class="text-secondary mb-4">For needs beyond these plans</p>
                    </div>
                    <div class="text-center mt-auto">
                        <a href="/contact" class="btn btn-outline-primary w-100">Contact us</a>
                    </div>
                </div>
            </div>
        </div>
        <div class="row mt-4">
            <div class="col-12 text-center">
                <p class="text-secondary mb-0">All security features are on every plan, including Free.
                    A limit only stops something new being added: what you already have keeps working.</p>
            </div>
        </div>

        <!-- Pricing Note -->
        <div class="row mt-5">
            <div class="col-12 text-center">
                <p class="text-secondary mb-0">
                    <small>Some paid plans include a free trial when you pay by card. The checkout page shows it before you pay.</small>
                </p>
            </div>
        </div>
    </div>
</section>

<!-- ========================================================================
     FAQ SECTION
     ======================================================================== -->
<section class="section-padding">
    <div class="container">
        <!-- Section Header -->
        <div class="row mb-5">
            <div class="col-12 text-center">
                <h2 class="display-5 fw-bold mb-3">
                    <span class="gradient-text">Frequently Asked Questions</span>
                </h2>
            </div>
        </div>

        <!-- FAQ Accordion -->
        <div class="row justify-content-center">
            <div class="col-lg-8">
                <div class="accordion" id="pricingFAQ">
                    <!-- FAQ 1 -->
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#faq1">
                                Can I change plans later?
                            </button>
                        </h2>
                        <div id="faq1" class="accordion-collapse collapse show" data-bs-parent="#pricingFAQ">
                            <div class="accordion-body">
                                A paid plan that is paid by card and renews automatically can be changed on the Billing page of your account, including between monthly and yearly. The change happens when the time you have paid for ends, and nothing is charged before then. Other plans cannot be changed online: contact support and we will help.
                            </div>
                        </div>
                    </div>

                    <!-- FAQ 2 -->
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq2">
                                Is there a free trial?
                            </button>
                        </h2>
                        <div id="faq2" class="accordion-collapse collapse" data-bs-parent="#pricingFAQ">
                            <div class="accordion-body">
                                Some paid plans include a free trial when you pay by card. The checkout page shows it before you pay. To cancel during a trial, use the Billing page of your account before the trial ends.
                            </div>
                        </div>
                    </div>

                    <!-- FAQ 3 -->
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq3">
                                What payment methods do you accept?
                            </button>
                        </h2>
                        <div id="faq3" class="accordion-collapse collapse" data-bs-parent="#pricingFAQ">
                            <div class="accordion-body">
                                We accept all major credit cards (Visa, MasterCard, American Express), Apple Pay and Google Pay.
                            </div>
                        </div>
                    </div>

                    <!-- FAQ 4 -->
                    <div class="accordion-item">
                        <h2 class="accordion-header">
                            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#faq4">
                                What happens if I reach a plan limit?
                            </button>
                        </h2>
                        <div id="faq4" class="accordion-collapse collapse" data-bs-parent="#pricingFAQ">
                            <div class="accordion-body">
                                Apps and team members you already have keep working, and you cannot add more until you
                                remove some or change plan. API requests over the hourly number are refused for a while.
                                Nothing extra is charged.
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ========================================================================
     CTA SECTION
     ======================================================================== -->
<section class="section-padding" style="background: linear-gradient(135deg, var(--primary-color) 0%, var(--secondary-color) 100%);">
    <div class="container">
        <div class="row justify-content-center text-center text-white">
            <div class="col-lg-8">
                <h2 class="display-4 fw-bold mb-4">Ready to Get Started?</h2>
                <p class="lead mb-5" style="opacity: 0.9;">
                    Start with our free tier and upgrade when you're ready. No credit card required.
                </p>
                <div class="d-flex gap-3 justify-content-center flex-wrap">
                    <a href="https://signula.id/register" class="btn btn-light btn-lg px-5 py-3">
                        <i class="fas fa-user-plus me-2"></i>Get Started Free
                    </a>
                    <a href="/contact" class="btn btn-outline-light btn-lg px-5 py-3">
                        <i class="fas fa-envelope me-2"></i>Contact us
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Billing Toggle JavaScript -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const toggleButtons = document.querySelectorAll('.billing-toggle');
    const monthlyPrices = document.querySelectorAll('.monthly-price');
    const annualPrices = document.querySelectorAll('.annual-price');
    const monthlyInfo = document.querySelectorAll('.monthly-info');
    const annualSavings = document.querySelectorAll('.annual-savings');

    toggleButtons.forEach(button => {
        button.addEventListener('click', function() {
            const billing = this.getAttribute('data-billing');

            // Update active state
            toggleButtons.forEach(btn => btn.classList.remove('active', 'btn-primary'));
            this.classList.add('active', 'btn-primary');

            // Toggle prices
            if (billing === 'annual') {
                monthlyPrices.forEach(el => el.style.display = 'none');
                annualPrices.forEach(el => el.style.display = 'inline');
                monthlyInfo.forEach(el => el.style.display = 'none');
                annualSavings.forEach(el => el.style.display = 'block');
            } else {
                monthlyPrices.forEach(el => el.style.display = 'inline');
                annualPrices.forEach(el => el.style.display = 'none');
                monthlyInfo.forEach(el => el.style.display = 'block');
                annualSavings.forEach(el => el.style.display = 'none');
            }
        });
    });
});
</script>

<style>
.billing-toggle {
    background: transparent;
    border: none;
    color: var(--text-secondary);
    transition: all var(--transition-fast);
}

.billing-toggle.active {
    background: var(--primary-color) !important;
    color: white !important;
}

.billing-toggle:hover {
    background: rgba(102, 126, 234, 0.1);
}
</style>

<?php
// Include footer component
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_html' . DIRECTORY_SEPARATOR . 'layout' . DIRECTORY_SEPARATOR . 'public-footer.php';
?>
