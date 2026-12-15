<?php
declare(strict_types=1);

/**
 * Starr Savers - /index.php  (STOREFRONT HOME)
 * Hero, delivery promises, category tiles, flash-deal and premium shelves, and the full
 * filterable catalogue (filters.js reads the data-filter-* hooks below).
 */

require_once __DIR__ . '/includes/helpers.php';

$pageTitle = '';
$nav       = 'home';
$scripts   = ['filters.js'];

$all       = fetch_catalogue();
$threshold = (float) setting('free_delivery_threshold', '0');
$returns   = (int) setting('returns_window_days', '7');
$bikeKg    = rtrim(rtrim(number_format((float) setting('bike_max_weight_kg', '15'), 2, '.', ''), '0'), '.');

$deals = array_values(array_filter($all, static fn (array $p): bool => deal_is_live($p) && (int) $p['stock_qty'] > 0));
$deals = array_slice($deals, 0, 10);
$premium = array_values(array_filter($all, static fn (array $p): bool => !empty($p['is_premium']) && (int) $p['stock_qty'] > 0));
$premium = array_slice($premium, 0, 10);

require __DIR__ . '/includes/header.php';
?>

<section class="hero" aria-labelledby="hero-title">
  <div>
    <h1 id="hero-title">Groceries, essentials and fashion, delivered fast.</h1>
    <p>Shop from your nearest <?= e((string) setting('store_name', 'Starr Savers')) ?> branch. Light orders go by bike in minutes, bigger ones by car, or collect in store for free.</p>
    <div class="hero__actions">
      <a class="btn btn--light btn--lg" href="#shop">Start shopping</a>
      <a class="btn btn--deal btn--lg" href="/index.php?deal=1#shop"><?= icon('bolt') ?> Today&rsquo;s deals</a>
    </div>
  </div>
  <div class="hero__panel" aria-hidden="true">
    <div class="hero__panel-row"><?= icon('bike') ?><div><strong>Bike delivery</strong><span>Orders up to <?= e($bikeKg) ?> kg, fastest option</span></div></div>
    <div class="hero__panel-row"><?= icon('store') ?><div><strong>Free collection</strong><span>Pick up from a branch</span></div></div>
    <div class="hero__panel-row"><?= icon('shield') ?><div><strong>Secure payment</strong><span>Card via Paystack or EFT</span></div></div>
  </div>
</section>

<div class="promise-row">
  <div class="promise"><span class="promise__icon"><?= icon('bike') ?></span><span>Bike or car<small>Chosen for you</small></span></div>
  <div class="promise"><span class="promise__icon"><?= icon('tag') ?></span><span><?= $threshold > 0 ? 'Free delivery' : 'Fair delivery fees' ?><small><?= $threshold > 0 ? 'Over ' . e(zar($threshold)) : 'Shown before you pay' ?></small></span></div>
  <div class="promise"><span class="promise__icon"><?= icon('shield') ?></span><span>Secure checkout<small>Card or EFT</small></span></div>
  <div class="promise"><span class="promise__icon"><?= icon('return') ?></span><span>Easy returns<small><?= $returns ?>-day cooling-off</small></span></div>
</div>

<?php if ($categories): ?>
<section class="section" aria-labelledby="cats-title">
  <div class="section__head"><h2 id="cats-title">Shop by category</h2></div>
  <div class="grid-categories">
<?php foreach ($categories as $c):
    $virtual = (int) $c['is_virtual'] === 1;
    $href = $virtual ? '/index.php?deal=1#shop' : '/index.php?cat=' . rawurlencode((string) $c['slug']) . '#shop';
    $cls = 'category-tile' . ($virtual ? ' category-tile--deal' : '') . ($c['slug'] === 'premium-selection' ? ' category-tile--premium' : ''); ?>
    <a class="<?= e($cls) ?>" href="<?= e($href) ?>"><span class="category-tile__icon"><?= icon((string) ($c['icon'] ?: 'bag')) ?></span><?= e($c['name']) ?></a>
<?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($deals): ?>
<section class="section" aria-labelledby="deals-title">
  <div class="section__head"><h2 id="deals-title">Flash deals</h2><a class="section__link" href="/index.php?deal=1#shop">See all</a></div>
  <div class="shelf">
<?php foreach ($deals as $p) { echo render_product_card($p), "\n"; } ?>
  </div>
</section>
<?php endif; ?>

<?php if ($premium): ?>
<section class="section" aria-labelledby="premium-title">
  <div class="section__head"><h2 id="premium-title">Premium selection</h2><a class="section__link" href="/index.php?premium=1#shop">See all</a></div>
  <div class="shelf">
<?php foreach ($premium as $p) { echo render_product_card($p), "\n"; } ?>
  </div>
</section>
<?php endif; ?>

<section class="section shop" id="shop" data-filter-root data-boundary="filters" aria-labelledby="shop-title">
  <div class="container">
    <div class="section__head"><h2 id="shop-title">All products</h2><span class="text-muted text-sm" data-results-count></span></div>
  </div>
  <div class="catalogue">
    <aside class="catalogue__filters" aria-label="Filters">
      <button type="button" class="btn btn--secondary btn--block hide-desktop" data-filter-toggle><?= icon('filter') ?> Filters <span class="badge" data-filter-active-count></span></button>
      <div class="filter-sticky" data-filter-panel>
        <div class="card" style="display:grid;gap:16px;margin-top:12px">
          <div class="field">
            <label class="field__label" for="f-search">Search</label>
            <input class="input" id="f-search" type="search" placeholder="Name or brand" autocomplete="off" data-filter-search>
          </div>

          <div class="field">
            <span class="field__label">Category</span>
            <div class="filter-list">
              <button type="button" class="chip" data-filter-category data-value="">All products</button>
<?php foreach ($categories as $c): if ((int) $c['is_virtual'] === 1) { continue; } ?>
              <button type="button" class="chip" data-filter-category data-value="<?= e((string) $c['slug']) ?>"><?= e($c['name']) ?></button>
<?php endforeach; ?>
            </div>
          </div>

          <div class="field">
            <span class="field__label">Price (R)</span>
            <div style="display:flex;gap:8px">
              <input class="input" type="number" min="0" inputmode="numeric" placeholder="Min" aria-label="Minimum price" data-filter-min>
              <input class="input" type="number" min="0" inputmode="numeric" placeholder="Max" aria-label="Maximum price" data-filter-max>
            </div>
          </div>

          <div style="display:grid;gap:10px">
            <label class="check"><input type="checkbox" data-filter-flag="instock"><span>In stock only</span></label>
            <label class="check"><input type="checkbox" data-filter-flag="deal"><span>Deals only</span></label>
            <label class="check"><input type="checkbox" data-filter-flag="premium"><span>Premium only</span></label>
          </div>

          <button type="button" class="btn btn--outline btn--block" data-filter-reset hidden>Clear filters</button>
        </div>
      </div>
    </aside>

    <div class="catalogue__main">
      <div style="display:flex;justify-content:flex-end;margin:12px 0">
        <div class="field" style="min-width:200px">
          <label class="sr-only" for="f-sort">Sort by</label>
          <select class="select" id="f-sort" data-filter-sort>
            <option value="relevance">Sort: Featured</option>
            <option value="price-asc">Price: low to high</option>
            <option value="price-desc">Price: high to low</option>
            <option value="name">Name: A to Z</option>
            <option value="discount">Biggest discount</option>
          </select>
        </div>
      </div>

      <div class="grid-products" data-filter-grid>
<?php foreach ($all as $p) { echo render_product_card($p), "\n"; } ?>
      </div>

      <div class="empty-state" data-filter-empty hidden>
        <?= icon('search') ?>
        <h2>No products match</h2>
        <p>Try a different search or clear your filters.</p>
      </div>
    </div>
  </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
