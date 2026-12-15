<?php
declare(strict_types=1);

/**
 * Starr Savers — /admin/categories.php
 * NEW: add, rename, re-order, hide and delete shop categories.
 * (Before this, categories could only be changed inside the database.)
 */

require_once __DIR__ . '/../includes/helpers.php';

start_session();
require_admin();
$pdo = db();

// Icons the shop can draw (names must exist inside icon() in includes/helpers.php).
$icons = ['basket' => 'Basket', 'shirt' => 'Clothing', 'crown' => 'Premium', 'bag' => 'Bag', 'tag' => 'Tag', 'star' => 'Star',
          'store' => 'Store', 'bolt' => 'Deals', 'grid' => 'Grid', 'home' => 'Home', 'car' => 'Car', 'bike' => 'Bike', 'card' => 'Card'];

/** Makes a web address name nobody else uses, e.g. "pet-care", then "pet-care-2". */
function unique_cat_slug(PDO $pdo, string $base): string
{
    $slug = $base; $n = 2;
    while (true) {
        $s = $pdo->prepare('SELECT 1 FROM categories WHERE slug = :s LIMIT 1');
        $s->execute([':s' => $slug]);
        if (!$s->fetch()) { return $slug; }
        $slug = $base . '-' . $n++;
    }
}

// ===========================================================================
// POST: save (add or edit) or delete
// ===========================================================================
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_verify()) { flash_set('error', 'Your session expired. Please try again.'); header('Location: /admin/categories.php'); exit; }
    try {
        $action = (string) ($_POST['action'] ?? '');
        $id = (int) ($_POST['id'] ?? 0);

        if ($action === 'delete') {
            $s = $pdo->prepare('SELECT is_virtual FROM categories WHERE id = :id');
            $s->execute([':id' => $id]);
            $row = $s->fetch();
            if (!$row) { throw new RuntimeException('Category not found.'); }
            if ((int) $row['is_virtual'] === 1) { throw new RuntimeException('Built-in categories (like Deals) cannot be deleted. Hide it instead.'); }
            $c = $pdo->prepare('SELECT COUNT(*) FROM products WHERE category_id = :id');
            $c->execute([':id' => $id]);
            $n = (int) $c->fetchColumn();
            if ($n > 0) { throw new RuntimeException('This category still has ' . $n . ' product(s). Move or delete them first, or hide the category instead.'); }
            $pdo->prepare('DELETE FROM categories WHERE id = :id')->execute([':id' => $id]);
            flash_set('success', 'Category deleted.');

        } elseif ($action === 'save') {
            $name   = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 60);
            $icon   = (string) ($_POST['icon'] ?? 'bag');
            $icon   = preg_match('/^[a-z]{2,20}$/', $icon) ? $icon : 'bag';
            $sort   = max(0, min(999, (int) ($_POST['sort_order'] ?? 0)));
            $active = !empty($_POST['is_active']) ? 1 : 0;
            if (mb_strlen($name) < 2) { throw new RuntimeException('Please enter a category name (at least 2 letters).'); }

            if ($id) {
                // Slug is left alone on purpose so existing shop links keep working.
                $pdo->prepare('UPDATE categories SET name = :n, icon = :i, sort_order = :s, is_active = :a WHERE id = :id')
                    ->execute([':n' => $name, ':i' => $icon, ':s' => $sort, ':a' => $active, ':id' => $id]);
                flash_set('success', 'Category saved.');
            } else {
                $slug = unique_cat_slug($pdo, slugify($name));
                $pdo->prepare('INSERT INTO categories (name, slug, icon, is_virtual, is_active, sort_order) VALUES (:n, :sl, :i, 0, :a, :s)')
                    ->execute([':n' => $name, ':sl' => $slug, ':i' => $icon, ':a' => $active, ':s' => $sort]);
                flash_set('success', 'Category added.');
            }
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (RuntimeException $e) {
        flash_set('error', $e->getMessage());
    } catch (Throwable $e) {
        error_log('[StarrSavers][admin-categories] ' . $e->getMessage());
        flash_set('error', 'Something went wrong. Nothing was saved.');
    }
    header('Location: /admin/categories.php');
    exit;
}

// ===========================================================================
// PAGE
// ===========================================================================
$adminNav = 'categories';
$adminTitle = 'Categories';
require __DIR__ . '/_header.php';

$cats = $pdo->query('SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id) AS product_count
                       FROM categories c ORDER BY c.sort_order, c.id')->fetchAll();

/** Prints one category form (existing row, or the blank "add" form when $c is null). */
$form = static function (?array $c) use ($icons): void {
    $isNew = $c === null;
    $c ??= ['id' => 0, 'name' => '', 'icon' => 'bag', 'sort_order' => 50, 'is_active' => 1, 'is_virtual' => 0, 'product_count' => 0, 'slug' => ''];
    $opts = $icons + [(string) $c['icon'] => (string) $c['icon']];   // keep an unusual existing icon selectable
    ?>
        <form method="post" class="card" style="display:grid;gap:12px;<?= !$isNew && !$c['is_active'] ? 'opacity:.65' : '' ?>">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <span class="category-tile__icon" style="width:40px;height:40px"><?= icon((string) ($c['icon'] ?: 'bag')) ?></span>
            <strong><?= $isNew ? 'Add a category' : e($c['name']) ?></strong>
<?php if (!$isNew): ?>
            <span class="text-xs text-muted"><?= (int) $c['product_count'] ?> product(s)</span>
<?php if ((int) $c['is_virtual'] === 1): ?><span class="badge">Built-in</span><?php endif; ?>
<?php endif; ?>
          </div>
          <div class="form-grid form-grid--3">
            <div class="field"><label>Name<input class="input" style="margin-top:6px" name="name" value="<?= e((string) $c['name']) ?>" maxlength="60" required></label></div>
            <div class="field"><label>Icon<select class="select" style="margin-top:6px" name="icon"><?php foreach ($opts as $k => $label): ?><option value="<?= e((string) $k) ?>"<?= $k === $c['icon'] ? ' selected' : '' ?>><?= e((string) $label) ?></option><?php endforeach; ?></select></label></div>
            <div class="field"><label>Order (small = first)<input class="input" style="margin-top:6px" name="sort_order" type="number" min="0" max="999" value="<?= (int) $c['sort_order'] ?>"></label></div>
          </div>
          <label class="check"><input type="checkbox" name="is_active" value="1"<?= $c['is_active'] ? ' checked' : '' ?>><span>Visible in the shop</span></label>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button class="btn btn--sm" type="submit" name="action" value="save"><?= $isNew ? 'Add category' : 'Save' ?></button>
<?php if (!$isNew && (int) $c['is_virtual'] !== 1): ?>
            <button class="btn btn--sm btn--ghost" style="--btn-fg:#B91C1C" type="submit" name="action" value="delete" onclick="return confirm('Delete this category?')">Delete</button>
<?php endif; ?>
          </div>
        </form>
<?php
};
?>
      <h1 style="margin-bottom:8px">Categories</h1>
      <p class="text-muted" style="max-width:720px;margin-bottom:16px">These appear in the shop menu and on the home page. A category with products cannot be deleted: hide it instead, or move its products first (Products &rarr; Edit).</p>
      <div style="display:grid;gap:12px;max-width:860px">
<?php foreach ($cats as $c) { $form($c); } ?>
        <div style="border-top:2px dashed var(--color-border);padding-top:12px"><?php $form(null); ?></div>
      </div>
<?php require __DIR__ . '/_footer.php'; ?>