<?php
require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/app/helpers/auth.php';

// only admins can access this page.
requireRole('admin');

$successMessage = '';

if (($_GET['updated'] ?? '') === '1') {
    $successMessage = 'Item report updated successfully.';
} elseif (($_GET['created'] ?? '') === '1') {
    $successMessage = 'Item report created successfully.';
}

// escape database values before displaying them in HTML.
function escapeItemHtml(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

// How many rows fit on one page.
const ITEMS_PER_PAGE = 10;

// Values from the filter form, taken from the URL: ?q=bag&category=Bags&status=Found&page=2
$searchTerm = trim((string) ($_GET['q'] ?? ''));
$categoryFilter = trim((string) ($_GET['category'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));

$items = [];
$categories = [];
$statuses = [];
$totalItems = 0;
$matchedTotal = 0;
$pages = 1;
$errorMessage = '';

try {
    // 1) One query gives the dropdown options AND the total number of reports.
    //    It counts how many items each category/status pair has.
    $summaryRows = $pdo->query('
        SELECT c.name_category, i.status_barang, COUNT(*) AS item_count
        FROM public.item AS i
        LEFT JOIN public.category AS c
            ON i.id_kategori = c.id_category
        GROUP BY c.name_category, i.status_barang
    ')->fetchAll();

    foreach ($summaryRows as $row) {
        $totalItems += (int) $row['item_count'];

        $categoryName = trim((string) ($row['name_category'] ?? ''));
        $statusName = trim((string) ($row['status_barang'] ?? ''));

        if ($categoryName !== '') {
            $categories[$categoryName] = $categoryName;
        }
        if ($statusName !== '') {
            $statuses[$statusName] = $statusName;
        }
    }

    natcasesort($categories);
    natcasesort($statuses);

    // 2) The item reports. Category and status are not encrypted, so the database filters them.
    //    "WHERE 1 = 1" is always true; it lets every filter below start with AND.
    $sql = '
        SELECT
            i.kode_laporan,
            i.nama_barang,
            i.status_barang,
            i.tanggal_ditemukan,
            i.detail_lokasi,
            c.name_category,
            u.name_user
        FROM public.item AS i
        LEFT JOIN public.category AS c
            ON i.id_kategori = c.id_category
        LEFT JOIN public."User" AS u
            ON i.id_user_pelapor = u.id_user
        WHERE 1 = 1';
    $params = [];

    if ($categoryFilter !== '') {
        $sql .= ' AND c.name_category = :category';
        $params['category'] = $categoryFilter;
    }

    if ($statusFilter !== '') {
        $sql .= ' AND i.status_barang = :status';
        $params['status'] = $statusFilter;
    }

    // The second ORDER BY value keeps the order stable when two reports share a time.
    $sql .= ' ORDER BY i.created_at DESC, i.kode_laporan DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    // Item names, locations and reporter names are stored encrypted.
    $items = Crypto::decryptRows($stmt->fetchAll());

    // 3) Search. Encrypted text cannot be searched by SQL, so it is searched here in PHP.
    if ($searchTerm !== '') {
        $needle = mb_strtolower($searchTerm);
        $items = array_values(array_filter($items, static function (array $row) use ($needle): bool {
            $text = mb_strtolower(implode(' ', [
                (string) $row['kode_laporan'],
                (string) ($row['nama_barang'] ?? ''),
                (string) ($row['name_category'] ?? ''),
                (string) ($row['detail_lokasi'] ?? ''),
                (string) ($row['name_user'] ?? ''),
                (string) ($row['status_barang'] ?? ''),
                (string) ($row['tanggal_ditemukan'] ?? ''),
            ]));
            return str_contains($text, $needle);
        }));
    }

    // 4) Pagination: count the matches, then keep only the rows of this page.
    $matchedTotal = count($items);
    $pages = max(1, (int) ceil($matchedTotal / ITEMS_PER_PAGE));
    $page = min($page, $pages);
    $items = array_slice($items, ($page - 1) * ITEMS_PER_PAGE, ITEMS_PER_PAGE);
} catch (PDOException $e) {
    // keep technical database details in the server log.
    error_log('Manage Items error: ' . $e->getMessage());
    $errorMessage = 'Unable to load item reports. Please try again later.';
}
?>
<?php

require_once dirname(__DIR__) . '/app/helpers/ui.php';


fiHead('Manage items | FindIT Admin', '../public/assets');
fiAdminNav('items');
?>

<main class="fi-main" id="main">
    <div class="fi-container">

        <?php
        fiPageHeader(
            'Campus lost & found / 01',
            'Manage<br><span>items.</span>',
            'Every item has a story. Keep track of reported belongings and help them find their way back.',
            number_format($totalItems),
            'Total reports'
        );
        ?>

        <section aria-labelledby="item-reports-heading">
            <div class="fi-section-head">
                <div>
                    <p class="fi-eyebrow mb-1">The inventory</p>
                    <h2 id="item-reports-heading">Item reports</h2>
                </div>
                <a href="add-item.php" class="btn btn-primary">+ Add item</a>
            </div>

            <?php if ($errorMessage !== ''): ?>

                <?php fiAlert('danger', $errorMessage); ?>

            <?php else: ?>

                <?php if ($successMessage !== ''): ?>
                    <?php fiAlert('success', $successMessage, true); ?>
                <?php endif; ?>

                <?php if ($totalItems === 0): ?>

                    <div class="fi-empty-boxed">
                        <?php
                        fiEmptyState(
                            'No item reports yet',
                            'When an item is reported, its information will appear here.',
                            '<a href="add-item.php" class="btn btn-primary">Add the first item</a>'
                        );
                        ?>
                    </div>

                <?php else: ?>

                    <form method="GET" action="items.php" class="fi-toolbar fi-toolbar--standalone" data-live-results="items-results">
                        <div class="fi-toolbar-field">
                            <label for="item-q">Search items</label>
                            <input
                                type="search"
                                class="form-control"
                                id="item-q"
                                name="q"
                                value="<?= fiE($searchTerm) ?>"
                                placeholder="Name, location, reporter or ID..."
                                autocomplete="off">
                        </div>

                        <div class="fi-toolbar-field">
                            <label for="item-cat">Category</label>
                            <select class="form-select" id="item-cat" name="category">
                                <option value="">All categories</option>
                                <?php foreach ($categories as $category): ?>
                                    <option value="<?= fiE($category) ?>"<?= $category === $categoryFilter ? ' selected' : '' ?>><?= fiE($category) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="fi-toolbar-field">
                            <label for="item-status">Status</label>
                            <select class="form-select" id="item-status" name="status">
                                <option value="">All statuses</option>
                                <?php foreach ($statuses as $statusOption): ?>
                                    <option value="<?= fiE($statusOption) ?>"<?= $statusOption === $statusFilter ? ' selected' : '' ?>><?= fiE($statusOption) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="fi-toolbar-field d-flex align-items-end gap-2">
                            <button type="submit" class="btn btn-primary flex-fill">Search</button>
                            <a href="items.php" class="btn btn-outline-secondary flex-fill">Reset</a>
                        </div>
                    </form>

                    <div id="items-results">
                    <?php if ($matchedTotal === 0): ?>
                        <div class="fi-empty-boxed">
                            <?php
                            fiEmptyState(
                                'No matching items',
                                'Try another search term or reset the filters.',
                                '',
                                '?'
                            );
                            ?>
                        </div>
                    <?php else: ?>

                    <div class="fi-table-panel">
                        <div class="fi-table-wrap">
                            <table class="table fi-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Report</th>
                                        <th scope="col">Item</th>
                                        <th scope="col">Category</th>
                                        <th scope="col">Location</th>
                                        <th scope="col">Reporter</th>
                                        <th scope="col">Date found</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="items-table-body">
                                    <?php foreach ($items as $item): ?>
                                        <?php
                                        $reportId = (string) $item['kode_laporan'];
                                        $itemName = (string) ($item['nama_barang'] ?? '');
                                        $categoryName = (string) ($item['name_category'] ?? '');
                                        $location = (string) ($item['detail_lokasi'] ?? '');
                                        $reporter = (string) ($item['name_user'] ?? '');
                                        $status = (string) ($item['status_barang'] ?? '');
                                        $dateFound = (string) ($item['tanggal_ditemukan'] ?? '');
                                        ?>
                                        <tr
                                            data-search="<?= fiE($searchText) ?>"
                                            data-category="<?= fiE($categoryName) ?>"
                                            data-status="<?= fiE($status) ?>">
                                            <td data-label="Report">
                                                <span class="fi-code">#<?= (int) $item['kode_laporan'] ?></span>
                                            </td>
                                            <td data-label="Item">
                                                <span class="fi-cell-name"><?= fiE($itemName) ?></span>
                                            </td>
                                            <td data-label="Category">
                                                <span class="fi-chip">
                                                    <?= fiOr($categoryName, 'Uncategorized') ?>
                                                </span>
                                            </td>
                                            <td data-label="Location">
                                                <?= fiOr($location, 'Not specified') ?>
                                            </td>
                                            <td data-label="Reporter">
                                                <?= fiOr($reporter, 'Unknown') ?>
                                            </td>
                                            <td data-label="Date found">
                                                <?= fiDate($dateFound) ?>
                                            </td>
                                            <td data-label="Status">
                                                <?php fiBadge($status, 'Unknown'); ?>
                                            </td>
                                            <td data-label="Action">
                                                <a
                                                    href="edit-item.php?id=<?= (int) $item['kode_laporan'] ?>"
                                                    class="btn btn-sm btn-outline-secondary">
                                                    Edit
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>

                                </tbody>
                            </table>
                        </div>
                    </div>

                    <?php fiPager($page, $pages, $matchedTotal, ITEMS_PER_PAGE, 'reports', ['q' => $searchTerm, 'category' => $categoryFilter, 'status' => $statusFilter]); ?>
                    <?php endif; ?>
                    </div>
                    
                <?php endif; ?>

            <?php endif; ?>
        </section>

    </div>
</main>

<?php fiFooter('Built for the IT student community.'); ?>
<?php fiScripts('../public/assets'); ?>
</body>

</html>