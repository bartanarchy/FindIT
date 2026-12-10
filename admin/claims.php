<?php
require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/app/helpers/auth.php';

// only admins can access this page.
requireRole('admin');

// escape database values before displaying them in HTML.
function escapeClaimHtml(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

// How many rows fit on one page.
const CLAIMS_PER_PAGE = 20;

// Values from the filter form, taken from the URL: ?q=laptop&status=Approved&page=2
$searchTerm = trim((string) ($_GET['q'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));

$claims = [];
$claimStatuses = [];
$totalClaims = 0;
$pendingCount = 0;
$matchedTotal = 0;
$pages = 1;
$errorMessage = '';

try {
    // 1) One query gives the status options, the total, and how many claims wait for review.
    $summaryRows = $pdo->query('
        SELECT status_klaim, COUNT(*) AS claim_count
        FROM public.claim
        GROUP BY status_klaim
    ')->fetchAll();

    foreach ($summaryRows as $row) {
        $statusName = trim((string) ($row['status_klaim'] ?? ''));
        $count = (int) $row['claim_count'];

        $totalClaims += $count;

        if ($statusName !== '') {
            $claimStatuses[$statusName] = $statusName;
        }
        if ($statusName === 'Pending Verification') {
            $pendingCount = $count;
        }
    }

    natcasesort($claimStatuses);

    // 2) The claims. Only the columns the table shows are loaded.
    //    The status is not encrypted, so the database filters it.
    $sql = '
        SELECT
            c.id_claim,
            c.kode_klaim,
            c.status_klaim,
            c.created_at,
            c.kode_pengambilan,
            i.kode_laporan,
            i.nama_barang,
            u.name_user,
            u.email_kampus
        FROM public.claim AS c
        LEFT JOIN public.item AS i
            ON c.id_item = i.kode_laporan
        LEFT JOIN public."User" AS u
            ON c.id_user_pengaju = u.id_user
        WHERE 1 = 1';
    $params = [];

    if ($statusFilter !== '') {
        $sql .= ' AND c.status_klaim = :status';
        $params['status'] = $statusFilter;
    }

    $sql .= ' ORDER BY c.created_at DESC NULLS LAST, c.id_claim DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    // Student names, emails, item names and pickup codes are stored encrypted.
    $claims = Crypto::decryptRows($stmt->fetchAll());

    // 3) Search. Encrypted text cannot be searched by SQL, so it is searched here in PHP.
    if ($searchTerm !== '') {
        $needle = mb_strtolower($searchTerm);
        $claims = array_values(array_filter($claims, static function (array $row) use ($needle): bool {
            $text = mb_strtolower(implode(' ', [
                (string) ($row['id_claim'] ?? ''),
                (string) ($row['kode_klaim'] ?? ''),
                (string) ($row['nama_barang'] ?? ''),
                (string) ($row['name_user'] ?? ''),
                (string) ($row['email_kampus'] ?? ''),
                (string) ($row['status_klaim'] ?? ''),
            ]));
            return str_contains($text, $needle);
        }));
    }

    // 4) Pagination: count the matches, then keep only the rows of this page.
    $matchedTotal = count($claims);
    $pages = max(1, (int) ceil($matchedTotal / CLAIMS_PER_PAGE));
    $page = min($page, $pages);
    $claims = array_slice($claims, ($page - 1) * CLAIMS_PER_PAGE, CLAIMS_PER_PAGE);
} catch (PDOException $e) {
    // keep database details in the server log, not in the page.
    error_log('Manage Claims error: ' . $e->getMessage());
    $errorMessage = 'Unable to load claim requests. Please try again later.';
}
?>
<?php

require_once dirname(__DIR__) . '/app/helpers/ui.php';

fiHead('Manage claims | FindIT Admin', '../public/assets');
fiAdminNav('claims');
?>

<main class="fi-main" id="main">
    <div class="fi-container">

        <?php
        fiPageHeader(
            'Campus lost & found / 02',
            'Manage<br><span>claims.</span>',
            'Review student claim requests and check the information submitted for each reported item.',
            number_format($totalClaims),
            'Total claims'
        );
        ?>

        <section aria-labelledby="claims-heading">
            <div class="fi-section-head">
                <div>
                    <p class="fi-eyebrow mb-1">Claim management</p>
                    <h2 id="claims-heading">Claim requests</h2>
                </div>

                <?php if ($pendingCount > 0): ?>
                    <span class="fi-badge fi-badge--warning">
                        <?= $pendingCount ?> waiting for review
                    </span>
                <?php endif; ?>
            </div>

            <?php if ($errorMessage !== ''): ?>

                <?php fiAlert('danger', $errorMessage); ?>

            <?php elseif ($totalClaims === 0): ?>

                <div class="fi-empty-boxed">
                    <?php
                    fiEmptyState(
                        'No claim requests yet',
                        'Student claim requests will appear here after they submit a claim for an item.'
                    );
                    ?>
                </div>

            <?php else: ?>

                <form method="GET" action="claims.php" class="fi-toolbar fi-toolbar--standalone" data-live-results="claims-results">
                    <div class="fi-toolbar-field">
                        <label for="claim-q">Search claims</label>
                        <input
                            type="search"
                            class="form-control"
                            id="claim-q"
                            name="q"
                            value="<?= fiE($searchTerm) ?>"
                            placeholder="Claim code, item or student..."
                            autocomplete="off">
                    </div>

                    <div class="fi-toolbar-field">
                        <label for="claim-status">Claim status</label>
                        <select class="form-select" id="claim-status" name="status">
                            <option value="">All statuses</option>
                            <?php foreach ($claimStatuses as $statusOption): ?>
                                <option value="<?= fiE($statusOption) ?>"<?= $statusOption === $statusFilter ? ' selected' : '' ?>><?= fiE($statusOption) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="fi-toolbar-field d-flex align-items-end gap-2">
                        <button type="submit" class="btn btn-primary flex-fill">Search</button>
                        <a href="claims.php" class="btn btn-outline-secondary flex-fill">Reset</a>
                    </div>
                </form>

                <div id="claims-results">
                <?php if ($matchedTotal === 0): ?>

                    <div class="fi-empty-boxed">
                        <?php
                        fiEmptyState(
                            'No matching claims',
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
                                        <th scope="col">Claim</th>
                                        <th scope="col">Item</th>
                                        <th scope="col">Student</th>
                                        <th scope="col">Submitted</th>
                                        <th scope="col">Claim status</th>
                                        <th scope="col">Pickup code</th>
                                        <th scope="col">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="claims-table-body">
                                    <?php foreach ($claims as $claim): ?>
                                        <?php
                                        $claimCode = (string) ($claim['kode_klaim'] ?? '');
                                        $itemName = (string) ($claim['nama_barang'] ?? '');
                                        $studentName = (string) ($claim['name_user'] ?? '');
                                        $studentEmail = (string) ($claim['email_kampus'] ?? '');
                                        $claimStatus = (string) ($claim['status_klaim'] ?? '');
                                        $submittedAt = (string) ($claim['created_at'] ?? '');
                                        $pickupCode = (string) ($claim['kode_pengambilan'] ?? '');
                                        ?>
                                        <tr>
                                            <td data-label="Claim">
                                                <span class="fi-cell-name">
                                                    <?= fiE($claimCode !== '' ? $claimCode : 'Claim #' . $claim['id_claim']) ?>
                                                </span>
                                                <span class="fi-cell-meta">
                                                    Internal ID: #<?= (int) $claim['id_claim'] ?>
                                                </span>
                                            </td>
                                            <td data-label="Item">
                                                <span class="fi-cell-name">
                                                    <?= fiOr($itemName, 'Item unavailable') ?>
                                                </span>
                                                <span class="fi-cell-meta">
                                                    <?= $claim['kode_laporan'] !== null
                                                        ? 'Report #' . (int) $claim['kode_laporan']
                                                        : 'No linked item' ?>
                                                </span>
                                            </td>
                                            <td data-label="Student">
                                                <span class="fi-cell-name">
                                                    <?= fiOr($studentName, 'Unknown student') ?>
                                                </span>
                                                <span class="fi-cell-meta"><?= fiE($studentEmail) ?></span>
                                            </td>
                                            <td data-label="Submitted">
                                                <?= fiDateTime($submittedAt) ?>
                                            </td>
                                            <td data-label="Status">
                                                <?php fiBadge($claimStatus); ?>
                                            </td>
                                            <td data-label="Pickup code">
                                                <?php if ($pickupCode !== ''): ?>
                                                    <span class="fi-code"><?= fiE($pickupCode) ?></span>
                                                <?php else: ?>
                                                    &mdash;
                                                <?php endif; ?>
                                            </td>
                                            <td data-label="Action">
                                                <a
                                                    href="claim-detail.php?id=<?= (int) $claim['id_claim'] ?>"
                                                    class="btn btn-sm btn-outline-secondary">
                                                    View details
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <?php fiPager($page, $pages, $matchedTotal, CLAIMS_PER_PAGE, 'claims', ['q' => $searchTerm, 'status' => $statusFilter]); ?>

                <?php endif; ?>
                </div>

            <?php endif; ?>
        </section>

    </div>
</main>

<?php fiFooter('Claim requests / Admin workspace'); ?>
<?php fiScripts('../public/assets'); ?>
</body>
</html>
