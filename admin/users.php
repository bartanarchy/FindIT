<?php
require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/app/helpers/auth.php';
require_once dirname(__DIR__) . '/app/helpers/ui.php';

// Admin only. This page is READ-ONLY: there is no edit or delete here, and the
// password hash is never selected from the database.
requireRole('admin');

const USERS_PER_PAGE = 20;

$page = max(1, (int) ($_GET['page'] ?? 1));
// Verification filter from the dropdown. Only these two values are accepted.
$filter = (string) ($_GET['verification'] ?? '');
if (!in_array($filter, ['verified', 'unverified'], true)) {
    $filter = '';
}

// Fixed text only (never user input), so it is safe to add to the SQL.
// Only students need email verification, so the filter looks at students only.
$where = '';
if ($filter === 'verified') {
    $where = " WHERE role_user = 'student' AND email_verified_at IS NOT NULL";
} elseif ($filter === 'unverified') {
    $where = " WHERE role_user = 'student' AND email_verified_at IS NULL";
}

$filteredTotal = 0;
$verifiedCount = 0;
$unverifiedCount = 0;
$users = [];
$total = 0;
$errorMessage = '';

try {
    $total = (int) $pdo->query('SELECT COUNT(*) FROM public."User"')->fetchColumn();
    // One query gives every number we need: all users, verified students, unverified students
    $countSql = <<<'SQL'
    SELECT
        COUNT(*) AS total,
        COUNT(*) FILTER (WHERE role_user = 'student' AND email_verified_at IS NOT NULL) AS verified,
        COUNT(*) FILTER (WHERE role_user = 'student' AND email_verified_at IS NULL) AS unverified
    FROM public."User"
SQL;
    $counts = $pdo->query($countSql)->fetch();
    $total = (int) ($counts['total'] ?? 0);
    $verifiedCount = (int) ($counts['verified'] ?? 0);
    $unverifiedCount = (int) ($counts['unverified'] ?? 0);

    // The number of rows for the chosen filter
    if ($filter === 'verified') {
        $filteredTotal = $verifiedCount;
    } elseif ($filter === 'unverified') {
        $filteredTotal = $unverifiedCount;
    } else {
        $filteredTotal = $total;
    }

    $pages = max(1, (int) ceil($filteredTotal / USERS_PER_PAGE));

    $stmt = $pdo->prepare('
        SELECT id_user, name_user, id_nim, email_kampus, role_user, email_verified_at, created_at
        FROM public."User"' . $where . '
        ORDER BY id_user ASC
        LIMIT :limit OFFSET :offset
    ');
    $stmt->bindValue(':limit', USERS_PER_PAGE, PDO::PARAM_INT);
    $stmt->bindValue(':offset', ($page - 1) * USERS_PER_PAGE, PDO::PARAM_INT);
    $stmt->execute();
    $users = Crypto::decryptRows($stmt->fetchAll());
} catch (PDOException $e) {
    error_log('[FindIT] User Management error: ' . $e->getMessage());
    $errorMessage = 'Unable to load users. Please try again later.';
    $pages = 1;
}

fiHead('User Management | FindIT Admin', '../public/assets');
fiAdminNav('users');
?>
<main class="fi-main" id="main">
    <div class="fi-container">
        <?php
        fiPageHeader(
            'Campus lost & found / Users',
            'User<br><span>management.</span>',
            'A read-only list of registered accounts.',
            number_format($total),
            'Registered users'
        );
        ?>
        <section aria-labelledby="users-heading">
            <div class="fi-section-head">
                <div>
                    <p class="fi-eyebrow mb-1">Accounts</p>
                    <h2 id="users-heading">Users</h2>
                </div>
                <nav class="fi-filter-track" aria-label="Filter users by verification status">
                <a class="fi-filter-pill fi-filter-pill--all<?= $filter === '' ? ' is-active' : '' ?>"
                href="users.php"<?= $filter === '' ? ' aria-current="true"' : '' ?>>
                    <span>All</span>
                    <span class="fi-pill-count"><?= number_format($total) ?></span>
                </a>
                <a class="fi-filter-pill fi-filter-pill--verified<?= $filter === 'verified' ? ' is-active' : '' ?>"
                href="?verification=verified"<?= $filter === 'verified' ? ' aria-current="true"' : '' ?>>
                    <span class="fi-pill-dot fi-pill-dot--verified" aria-hidden="true"></span>
                    <span>Verified</span>
                    <span class="fi-pill-count"><?= number_format($verifiedCount) ?></span>
                </a>
                <a class="fi-filter-pill fi-filter-pill--unverified<?= $filter === 'unverified' ? ' is-active' : '' ?>"
                href="?verification=unverified"<?= $filter === 'unverified' ? ' aria-current="true"' : '' ?>>
                    <span class="fi-pill-dot fi-pill-dot--unverified" aria-hidden="true"></span>
                    <span>Not verified</span>
                    <span class="fi-pill-count"><?= number_format($unverifiedCount) ?></span>
                </a>
            </nav>
            </div>

            <?php if ($errorMessage !== ''): ?>
                <?php fiAlert('danger', $errorMessage); ?>
            <?php elseif ($filteredTotal === 0): ?>
            <div class="fi-empty-boxed">
                <?php
                if ($filter === '') {
                    fiEmptyState('No users yet', 'Registered accounts will appear here.');
                } else {
                    fiEmptyState('No users match this filter', 'Try a different verification status.');
                }
                ?>
            </div>
            <?php else: ?>
                <div class="fi-table-panel">
                    <div class="fi-table-wrap">
                        <table class="table fi-table">
                            <thead>
                                <tr>
                                    <th scope="col">ID</th>
                                    <th scope="col">Name</th>
                                    <th scope="col">NIM</th>
                                    <th scope="col">Email</th>
                                    <th scope="col">Role</th>
                                    <th scope="col">Verification</th>
                                    <th scope="col">Registered</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($users as $u): ?>
                                    <tr>
                                        <td data-label="ID"><span class="fi-code">#<?= (int) $u['id_user'] ?></span></td>
                                        <td data-label="Name"><span class="fi-cell-name"><?= fiE((string) $u['name_user']) ?></span></td>
                                        <td data-label="NIM"><?= fiOr((string) ($u['id_nim'] ?? ''), '–') ?></td>
                                        <td data-label="Email"><?= fiE((string) $u['email_kampus']) ?></td>
                                        <td data-label="Role"><?php fiBadge(ucfirst((string) $u['role_user']), 'Unknown'); ?></td>
                                        <td data-label="Verification"><?php fiVerifiedBadge((string) $u['role_user'], $u['email_verified_at'] ?? null); ?></td>
                                        <td data-label="Registered"><?= fiDate((string) ($u['created_at'] ?? '')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <?php if ($pages > 1): ?>
                    <nav class="fi-results-bar" aria-label="Pagination">
                        <p>Page <strong><?= $page ?></strong> of <?= $pages ?></p>
                        <div class="d-flex gap-2">
                            <?php if ($page > 1): ?>
                                <a class="btn btn-sm btn-outline-secondary" href="?page=<?= $page - 1 ?>&verification=<?= fiE($filter) ?>">Previous</a>
                            <?php endif; ?>
                            <?php if ($page < $pages): ?>
                                <a class="btn btn-sm btn-outline-secondary" href="?page=<?= $page + 1 ?>&verification=<?= fiE($filter) ?>">Next</a>
                            <?php endif; ?>
                        </div>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>
</main>
<?php fiFooter('Admin workspace'); ?>
<?php fiScripts('../public/assets'); ?>
</body>
</html>