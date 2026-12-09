<?php

// This file loads the database connection and login session helpers.
require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/app/helpers/auth.php';

// How many cards fit on one page.
const ITEMS_PER_PAGE = 15;

// Values from the search form, taken from the URL: ?q=bag&category=Bags&page=2
$searchTerm = trim((string) ($_GET['q'] ?? ''));
$categoryFilter = trim((string) ($_GET['category'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));

try {
    // 1) Categories that have found items, with how many items each one has 
    // this feeds the dropdown and the big "Items waiting" number.
    $categoryStmt = $pdo->prepare('
        SELECT c.name_category, COUNT(*) AS item_count
        FROM public.item AS i
        INNER JOIN public.category AS c
            ON i.id_kategori = c.id_category
        WHERE i.status_barang = :status
        GROUP BY c.name_category
        ORDER BY c.name_category
    ');
    $categoryStmt->execute(['status' => 'Found']);
    $categoryRows = $categoryStmt->fetchAll();

    $categoryNames = array_column($categoryRows, 'name_category');
    $totalItems = (int) array_sum(array_column($categoryRows, 'item_count'));

    // 2) The items themselves, WITHOUT the photo (photos are heavy, they come later).
    $sql = '
        SELECT i.kode_laporan, i.nama_barang, i.detail_lokasi, i.tanggal_ditemukan, c.name_category
        FROM public.item AS i
        INNER JOIN public.category AS c
            ON i.id_kategori = c.id_category
        WHERE i.status_barang = :status';
    $params = ['status' => 'Found'];

    // The category is not encrypted, so the database can filter it.
    if ($categoryFilter !== '') {
        $sql .= ' AND c.name_category = :category';
        $params['category'] = $categoryFilter;
    }

    // The second ORDER BY value keeps the order stable when two items share a date.
    $sql .= ' ORDER BY i.tanggal_ditemukan DESC, i.kode_laporan DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    // Item text is stored encrypted; decrypt it for display.
    $items = Crypto::decryptRows($stmt->fetchAll());

    // 3) Search. The item name and location are encrypted, so SQL cannot search them.
    //    We search here in PHP, after decrypting.
    if ($searchTerm !== '') {
        $needle = mb_strtolower($searchTerm);
        $items = array_values(array_filter($items, static function (array $row) use ($needle): bool {
            $text = mb_strtolower(implode(' ', [
                (string) ($row['nama_barang'] ?? ''),
                (string) ($row['name_category'] ?? ''),
                (string) ($row['detail_lokasi'] ?? ''),
            ]));
            return str_contains($text, $needle);
        }));
    }

    // 4) Pagination: count the matches, then keep only the items of this page.
    $matchedTotal = count($items);
    $pages = max(1, (int) ceil($matchedTotal / ITEMS_PER_PAGE));
    $page = min($page, $pages);
    $items = array_slice($items, ($page - 1) * ITEMS_PER_PAGE, ITEMS_PER_PAGE);

    // 5) Load the photos of ONLY the items on this page.
    $photoSrcById = [];

    if ($items !== []) {
        $ids = array_map(static fn(array $row): int => (int) $row['kode_laporan'], $items);
        $marks = implode(',', array_fill(0, count($ids), '?'));   // "?,?,?" one mark per id

        $photoStmt = $pdo->prepare(
            'SELECT kode_laporan, photo_url FROM public.item WHERE kode_laporan IN (' . $marks . ')'
        );
        $photoStmt->execute($ids);

        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];

        foreach ($photoStmt->fetchAll() as $row) {
            $photoData = $row['photo_url'];

            // Convert PostgreSQL LOB stream into binary string.
            if (is_resource($photoData)) {
                $photoData = stream_get_contents($photoData);
            }

            if (is_string($photoData) && $photoData !== '') {
                $mimeType = $fileInfo->buffer($photoData);

                if (in_array($mimeType, $allowedTypes, true)) {
                    $photoSrcById[(int) $row['kode_laporan']] =
                        'data:' . $mimeType . ';base64,' . base64_encode($photoData);
                }
            }
        }
    }

    foreach ($items as &$item) {
        $item['photo_src'] = $photoSrcById[(int) $item['kode_laporan']] ?? null;
    }
    unset($item);
} catch (PDOException $e) {
    // Keep database details in the server log.
    error_log('[FindIT] Failed to retrieve items: ' . $e->getMessage());

    http_response_code(500);
    exit('Sorry, the item catalog is currently unavailable.');
}

$user = currentUser();

function escapeHome(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

?>
<?php

require_once dirname(__DIR__) . '/app/helpers/ui.php';


fiHead('FindIT - Lost and Found');
fiPublicNav($user, 'home');
?>

<!-- Boostrap  -->
<main class="fi-main" id="main">
    <div class="fi-container">
    <?php
    // Show the one-time message set by report-item.php, then forget it.
    if (!empty($_SESSION['home_flash'])) {
        fiAlert('success', (string) $_SESSION['home_flash'], true);
        unset($_SESSION['home_flash']);
    }
    ?>
        <header class="fi-hero">
            <div class="fi-hero-text">
                <p class="fi-eyebrow">Campus lost &amp; found / FindIT</p>
                <h1 class="fi-title">Lost something?<br><span>FindIT.</span></h1>
                <p class="fi-lead">
                    Find your lost belongings and help others find theirs.<br>
                    Browse the items found around campus below.
                </p>

                <div class="fi-hero-actions">
                    <?php if ($user && $user['role'] === 'student'): ?>
                        <a href="report-item.php" class="btn btn-primary">+ Report found item</a>
                        <a href="my-claims.php" class="btn btn-outline-secondary">My claims</a>
                    <?php elseif ($user && $user['role'] === 'admin'): ?>
                        <a href="../admin/index.php" class="btn btn-primary">Open admin dashboard</a>
                    <?php else: ?>
                        <a href="register.php" class="btn btn-primary">Create an account</a>
                        <a href="login.php" class="btn btn-outline-secondary">Sign in</a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="fi-count" role="group" aria-label="Items waiting for their owners">
                <span class="fi-count-number"><?= number_format($totalItems) ?></span>
                <span class="fi-count-label">Items waiting</span>
            </div>
        </header>

        <section aria-labelledby="found-items-heading">
            <div class="fi-section-head">
                <div>
                    <p class="fi-eyebrow mb-1">The inventory</p>
                    <h2 id="found-items-heading">Found items</h2>
                </div>
            </div>

            <?php if ($totalItems === 0): ?>

                <div class="fi-empty-boxed">
                    <?php
                    fiEmptyState(
                        'No found items yet',
                        'Found item reports will appear here as soon as they are available.',
                        ($user && $user['role'] === 'student')
                            ? '<a href="report-item.php" class="btn btn-primary">Report a found item</a>'
                            : ''
                    );
                    ?>
                </div>

            <?php else: ?>
                    <form method="GET" action="index.php" class="fi-toolbar fi-toolbar--standalone">
                        <div class="fi-toolbar-field">
                            <label for="home-q">Search items</label>
                            <input
                                type="search"
                                class="form-control"
                                id="home-q"
                                name="q"
                                value="<?= fiE($searchTerm) ?>"
                                placeholder="Item name, category, or location..."
                                autocomplete="off">
                        </div>

                        <div class="fi-toolbar-field">
                            <label for="home-cat">Category</label>
                            <select class="form-select" id="home-cat" name="category">
                                <option value="">All categories</option>
                                <?php foreach ($categoryNames as $categoryName): ?>
                                    <option value="<?= fiE($categoryName) ?>"<?= $categoryName === $categoryFilter ? ' selected' : '' ?>>
                                        <?= fiE($categoryName) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="fi-toolbar-field d-flex align-items-end gap-2">
                            <button type="submit" class="btn btn-primary flex-fill">Search</button>
                            <a href="index.php" class="btn btn-outline-secondary flex-fill">Reset</a>
                        </div>
                    </form>

            <div id="home-results">
                <?php if ($matchedTotal === 0): ?>
                    <div class="fi-empty-boxed mt-3">
                        <?php
                        fiEmptyState(
                            'No matching items',
                            'Try a different search term or choose another category.',
                            '',
                            '?'
                        );
                        ?>
                    </div>
                <?php else: ?>

                <div class="fi-item-grid">
                    <?php foreach ($items as $item): ?>
                        <?php
                        $searchText = mb_strtolower(implode(' ', [
                            (string) ($item['nama_barang'] ?? ''),
                            (string) ($item['name_category'] ?? ''),
                            (string) ($item['detail_lokasi'] ?? ''),
                        ]));
                        ?>
                        
                        <article
                            class="fi-item-card"
                            data-item-card
                            data-search="<?= fiE($searchText) ?>"
                            data-category="<?= fiE($item['name_category'] ?? '') ?>">

                            <div class="fi-item-card-image">
                                <?php if (!empty($item['photo_src'])): ?>
                                    <img
                                        src="<?= fiE($item['photo_src']) ?>"
                                        alt="<?= fiE($item['nama_barang']) ?>"
                                        loading="lazy">
                                <?php else: ?>
                                    <div class="fi-item-card-placeholder">
                                        <span>FindIT</span>
                                        <small>No photo available</small>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="fi-item-card-content">
                                <div class="fi-item-card-top">
                                    <span class="fi-chip">
                                        <?= fiOr($item['name_category'] ?? '', 'Uncategorized') ?>
                                    </span>
                                    <span class="fi-item-card-id">
                                        #<?= (int) $item['kode_laporan'] ?>
                                    </span>
                                </div>

                                <h3 class="fi-item-card-title">
                                    <?= fiE($item['nama_barang']) ?>
                                </h3>

                                <div class="fi-item-card-meta">
                                    <div class="fi-field">
                                        <span class="fi-field-label">Location</span>
                                        <p class="fi-field-value">
                                            <?= fiOr($item['detail_lokasi'] ?? '', 'Not specified') ?>
                                        </p>
                                    </div>

                                    <div class="fi-field">
                                        <span class="fi-field-label">Date found</span>
                                        <p class="fi-field-value">
                                            <?= fiDate($item['tanggal_ditemukan'] ?? '') ?>
                                        </p>
                                    </div>
                                </div>

                                <div class="fi-item-card-footer">
                                    <a
                                        class="btn btn-outline-secondary w-100"
                                        href="item-detail.php?id=<?= (int) $item['kode_laporan'] ?>">
                                        View details
                                    </a>
                                </div>
                            </div>
                        </article>

                    <?php endforeach; ?>
                </div>
                <?php fiPager($page, $pages, $matchedTotal, ITEMS_PER_PAGE, 'items', ['q' => $searchTerm, 'category' => $categoryFilter]); ?>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </section>
    </div>
</main>

<?php fiFooter(); ?>
<?php fiScripts('assets'); ?>
</body>

</html>