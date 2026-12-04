<?php

require_once dirname(__DIR__) . '/config/config.php';
require_once dirname(__DIR__) . '/app/helpers/auth.php';
require_once dirname(__DIR__) . '/app/helpers/csrf.php';
require_once dirname(__DIR__) . '/app/helpers/notifications.php';

// Only admins can access claim details.
requireRole('admin');

$claimId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

$claim = null;
$errorMessage = '';
$actionMessage = '';
$actionError = '';

// Validate the claim ID before querying the database.
if (!$claimId || $claimId < 1) {
    http_response_code(400);
    $errorMessage = 'Invalid claim ID.';
} else {
    // Load the claim and its related item, student, and admin information.
    try {
        $sql = '
            SELECT
                c.id_claim,
                c.kode_klaim,
                c.status_klaim,
                c.created_at,
                c.updated_at,
                c.lokasi_kehilangan,
                c.terakhir_di_lihat,
                c.ciri_khusus_claim,
                c.catatan_admin,
                c.kode_pengambilan,
                c.lokasi_pengambilan,
                i.kode_laporan,
                i.nama_barang,
                i.status_barang,
                i.detail_lokasi,
                i.tanggal_ditemukan,
               i.ciri_umum,
i.ciri_khusus,
CASE
    WHEN i.photo_url IS NOT NULL
    THEN REPLACE(ENCODE(i.photo_url, \'base64\'), CHR(10), \'\')
    ELSE NULL
END AS photo_base64,
u.name_user,
u.email_kampus,
                u.no_telp,
                a.nama_admin
            FROM public.claim AS c
            LEFT JOIN public.item AS i
                ON c.id_item = i.kode_laporan
            LEFT JOIN public."User" AS u
                ON c.id_user_pengaju = u.id_user
            LEFT JOIN public.admin AS a
                ON c.id_admin_verifikator = a.id_admin
            WHERE c.id_claim = :claim_id
            LIMIT 1
        ';

        $stmt = $pdo->prepare($sql);
        $stmt->execute(['claim_id' => $claimId]);
        $claim = $stmt->fetch() ?: null;
        $claim = $claim ? Crypto::decryptRow($claim) : null;
        if ($claim) {
            $claim['photo_src'] = null;

            $photoBase64 = $claim['photo_base64'] ?? '';

            if (is_string($photoBase64) && $photoBase64 !== '') {
                $photoData = base64_decode($photoBase64, true);

                if ($photoData !== false) {
                    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                    $mimeType = $fileInfo->buffer($photoData);

                    $allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];

                    if (in_array($mimeType, $allowedTypes, true)) {
                        $claim['photo_src'] = 'data:' . $mimeType . ';base64,' . base64_encode($photoData);
                    }
                }
            }

            unset($claim['photo_base64']);
        }

        if (!$claim) {
            http_response_code(404);
            $errorMessage = 'Claim request not found.';
        }
    } catch (PDOException $e) {
        error_log('[FindIT] Claim detail error: ' . $e->getMessage());

        http_response_code(500);
        $errorMessage = 'Unable to load this claim request. Please try again later.';
    }
}

// Process an admin decision only when the requested claim exists.
if ($claim && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $decision = $_POST['decision'] ?? '';
    $adminNote = $_POST['catatan_admin'] ?? '';
    $pickupLocation = $_POST['lokasi_pengambilan'] ?? '';

    // Normalize submitted values before validating them.
    $csrfToken = is_string($csrfToken) ? $csrfToken : '';
    $decision = is_string($decision) ? $decision : '';
    $adminNote = is_string($adminNote) ? trim($adminNote) : '';
    $pickupLocation = is_string($pickupLocation)
        ? trim($pickupLocation)
        : '';

    if (!verifyCsrfToken($csrfToken)) {
        $actionError = 'Your form session has expired. Refresh the page and try again.';
    } elseif (!in_array($decision, ['approve', 'reject'], true)) {
        $actionError = 'Invalid decision. Please choose approve or reject.';
    } elseif ($adminNote === '') {
        $actionError = 'Please enter an admin note explaining your decision.';
    } elseif (mb_strlen($adminNote) > 5000) {
        $actionError = 'The admin note must not exceed 5,000 characters.';
    } elseif (
        $decision === 'approve'
        && ($pickupLocation === '' || mb_strlen($pickupLocation) > 100)
    ) {
        $actionError = 'Enter a pickup location of no more than 100 characters.';
    } else {
        $admin = currentUser();
        $adminId = (int) ($admin['id'] ?? 0);

        if ($adminId < 1) {
            $actionError = 'Your admin session is invalid. Please sign in again.';
        } else {
            try {
                // Use one transaction so related claim and item updates stay consistent.
                $pdo->beginTransaction();

                // Lock the selected claim to prevent simultaneous decisions.
                $lockStmt = $pdo->prepare(
                    '
                    SELECT id_claim, id_item, id_user_pengaju, status_klaim
                    FROM public.claim
                    WHERE id_claim = :claim_id
                    FOR UPDATE
                    '
                );

                $lockStmt->execute(['claim_id' => $claimId]);
                $lockedClaim = $lockStmt->fetch();

                if (!$lockedClaim) {
                    throw new RuntimeException('Claim request not found.');
                }

                // Only pending claims can receive an admin decision.
                if ($lockedClaim['status_klaim'] !== 'Pending Verification') {
                    throw new RuntimeException(
                        'This claim has already been reviewed and cannot be changed again.'
                    );
                }

                // Get the item linked to the selected claim.
                $itemId = (int) ($lockedClaim['id_item'] ?? 0);

                // Check item availability before approving the claim.
                if ($decision === 'approve') {
                    if ($itemId < 1) {
                        throw new RuntimeException(
                            'This claim is not linked to an available item.'
                        );
                    }

                    // Lock the item so another transaction cannot change its status concurrently.
                    $itemLockStmt = $pdo->prepare(
                        '
                        SELECT status_barang, id_user_pelapor
                        FROM public.item
                        WHERE kode_laporan = :item_id
                        FOR UPDATE
                        '
                    );

                    $itemLockStmt->execute(['item_id' => $itemId]);
                    $lockedItem = $itemLockStmt->fetch();

                    // (sheva)
                    // Safety net: never approve a claim made by the item's own reporter.
                    if (
                        $lockedItem
                        && (int) $lockedItem['id_user_pelapor']
                        === (int) $lockedClaim['id_user_pengaju']
                    ) {
                        throw new RuntimeException(
                            'This claim cannot be approved because the claimant reported this item. '
                                . 'Please reject it.'
                        );
                    }

                    // An item can only be claimed while it is marked as found.
                    if (
                        !$lockedItem
                        || $lockedItem['status_barang'] !== 'Found'
                    ) {
                        throw new RuntimeException(
                            'This item is no longer available for approval.'
                        );
                    }
                }

                // Prepare the decision details for the selected claim.
                if ($decision === 'approve') {
                    $newStatus = 'Approved';
                    $pickupCode = 'PICK-' . strtoupper(bin2hex(random_bytes(4)));
                    $savedPickupLocation = $pickupLocation;
                } else {
                    $newStatus = 'Rejected';
                    $pickupCode = null;
                    $savedPickupLocation = null;
                }

                // Save the admin decision only if the claim is still pending.
                $updateStmt = $pdo->prepare(
                    '
                    UPDATE public.claim
                    SET status_klaim = :status,
                        catatan_admin = :admin_note,
                        id_admin_verifikator = :admin_id,
                        kode_pengambilan = :pickup_code,
                        lokasi_pengambilan = :pickup_location,
                        updated_at = CURRENT_TIMESTAMP
                    WHERE id_claim = :claim_id
                      AND status_klaim = :pending_status
                    '
                );

                $updateStmt->execute([
                    'status' => $newStatus,
                    'admin_note' => Crypto::protect('catatan_admin', $adminNote),
                    'admin_id' => $adminId,
                    'pickup_code' => Crypto::protect('kode_pengambilan', $pickupCode),
                    'pickup_location' => Crypto::protect('lokasi_pengambilan', $savedPickupLocation),
                    'claim_id' => $claimId,
                    'pending_status' => 'Pending Verification',
                ]);

                // Stop the transaction if the selected claim was not updated.
                if ($updateStmt->rowCount() !== 1) {
                    throw new RuntimeException(
                        'The claim was not updated. Reload the page and try again.'
                    );
                }

                // Tell the student about the decision. This runs in the same transaction as the
                // decision, and the dedupe key (claim + decision) means one decision = one
                // notification, even if the request is repeated.
                $itemName = trim((string) ($claim['nama_barang'] ?? '')) !== ''
                    ? (string) $claim['nama_barang']
                    : 'your reported item';
                $claimantId = (int) $lockedClaim['id_user_pengaju'];

                if ($decision === 'approve') {
                    $approvedMessage = 'Your claim for "' . $itemName . '" has been approved. '
                        . 'Open My Claims to see your pickup code and QR code.';
                    if ($savedPickupLocation !== null && $savedPickupLocation !== '') {
                        $approvedMessage .= ' Pickup location: ' . $savedPickupLocation . '.';
                    }

                    FiNotify::create($pdo, [
                        'user_id' => $claimantId,
                        'claim_id' => $claimId,
                        'item_id' => $itemId > 0 ? $itemId : null,
                        'type' => 'claim_approved',
                        'title' => 'Claim approved',
                        'message' => $approvedMessage,
                        'link' => 'my-claims.php#claim-' . $claimId,
                        'dedupe_key' => 'claim:' . $claimId . ':approved',
                    ]);
                } else {
                    // Show the admin's note to the claimant (kept short for the notification).
                    FiNotify::create($pdo, [
                        'user_id' => $claimantId,
                        'claim_id' => $claimId,
                        'item_id' => $itemId > 0 ? $itemId : null,
                        'type' => 'claim_rejected',
                        'title' => 'Claim rejected',
                        'message' => 'Your claim for "' . $itemName . '" could not be approved. '
                            . 'Admin note: ' . mb_strimwidth($adminNote, 0, 300, '...'),
                        'link' => 'my-claims.php#claim-' . $claimId,
                        'dedupe_key' => 'claim:' . $claimId . ':rejected',
                    ]);
                }

                // Update the item and resolve competing claims only after approval.
                if ($decision === 'approve') {
                    // Approval issues the pickup code (the student's QR code contains it)
                    // and marks the item as Claimed so nobody else can claim it.
                    // The item photo is deleted at the same moment (photo_url = NULL), so no
                    // old photos pile up in the database or in the backups.
                    $claimItemStmt = $pdo->prepare(
                        "UPDATE public.item
                         SET status_barang = 'Claimed',
                             photo_url = NULL
                         WHERE kode_laporan = :item_id
                           AND status_barang = 'Found'"
                    );
                    $claimItemStmt->execute(['item_id' => $itemId]);

                    if ($claimItemStmt->rowCount() !== 1) {
                        throw new RuntimeException(
                            'This item is no longer available for approval.'
                        );
                    }

                    // Reject other pending claims because this item has already been claimed.
                    // RETURNING provides the claimants who need an automatic-rejection notification.
                    $rejectOtherClaimsStmt = $pdo->prepare(
                        '
                        UPDATE public.claim
                        SET status_klaim = :rejected_status,
                            catatan_admin = :admin_note,
                            id_admin_verifikator = :admin_id,
                            kode_pengambilan = NULL,
                            lokasi_pengambilan = NULL,
                            updated_at = CURRENT_TIMESTAMP
                        WHERE id_item = :item_id
                          AND id_claim <> :approved_claim_id
                          AND status_klaim = :pending_status
                        RETURNING id_claim, id_user_pengaju
                        '
                    );

                    $rejectOtherClaimsStmt->execute([
                        'rejected_status' => 'Rejected',
                        'admin_note' => Crypto::protect(
                            'catatan_admin',
                            'This item has already been claimed by another student.'
                        ),
                        'admin_id' => $adminId,
                        'item_id' => $itemId,
                        'approved_claim_id' => $claimId,
                        'pending_status' => 'Pending Verification',
                    ]);

                    // Notify every student whose pending claim was automatically rejected.
                    $rejectedClaims = $rejectOtherClaimsStmt->fetchAll();

                    foreach ($rejectedClaims as $rejectedClaim) {
                        FiNotify::create($pdo, [
                            'user_id' => (int) $rejectedClaim['id_user_pengaju'],
                            'claim_id' => (int) $rejectedClaim['id_claim'],
                            'item_id' => $itemId,
                            'type' => 'claim_rejected',
                            'title' => 'Claim rejected',
                            'message' => 'Your claim for "' . $itemName . '" could not be approved because '
                                . 'this item has already been returned to another student.',
                            'link' => 'my-claims.php#claim-' . (int) $rejectedClaim['id_claim'],
                            'dedupe_key' => 'claim:' . (int) $rejectedClaim['id_claim'] . ':rejected',
                        ]);
                    }

                    // Let the student who found and reported the item know it reached its owner.
                    $reporterId = (int) ($lockedItem['id_user_pelapor'] ?? 0);
                    if ($reporterId > 0 && $reporterId !== $claimantId) {
                        FiNotify::create($pdo, [
                            'user_id' => $reporterId,
                            'claim_id' => null,
                            'item_id' => $itemId,
                            'type' => 'item_claimed',
                            'title' => 'Your found item was returned',
                            'message' => 'The item you reported, "' . $itemName . '", has been claimed by its '
                                . 'owner. Thank you for helping a fellow student.',
                            'link' => 'item-detail.php?id=' . $itemId,
                            'dedupe_key' => 'item:' . $itemId . ':returned',
                        ]);
                    }
                }

                // Commit only after all required updates have succeeded.
                $pdo->commit();

                // Redirect to prevent the form from being submitted again on refresh.
                header(
                    'Location: claim-detail.php?id=' . $claimId . '&updated=1'
                );
                exit;
            } catch (Throwable $e) {
                // Undo all database changes if any part of the transaction fails.
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                error_log('[FindIT] Claim decision failed: ' . $e->getMessage());

                $actionError = $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Unable to save the decision. Please try again.';
            }
        }
    }
}

// Reload the claim to display its latest status and decision details.
if ($claimId && $errorMessage === '') {
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['claim_id' => $claimId]);
        $claim = $stmt->fetch() ?: null;
        $claim = $claim ? Crypto::decryptRow($claim) : null;
        if ($claim) {
            $claim['photo_src'] = null;

            $photoBase64 = $claim['photo_base64'] ?? '';

            if (is_string($photoBase64) && $photoBase64 !== '') {
                $photoData = base64_decode($photoBase64, true);

                if ($photoData !== false) {
                    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
                    $mimeType = $fileInfo->buffer($photoData);

                    $allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];

                    if (in_array($mimeType, $allowedTypes, true)) {
                        $claim['photo_src'] = 'data:' . $mimeType . ';base64,' . base64_encode($photoData);
                    }
                }
            }

            unset($claim['photo_base64']);
        }
    } catch (PDOException $e) {
        error_log('[FindIT] Failed to refresh claim details: ' . $e->getMessage());

        if ($errorMessage === '') {
            $errorMessage = 'Unable to refresh this claim request. Please try again later.';
        }
    }
}

// Display a success message after the decision has been saved.
if (isset($_GET['updated']) && $_GET['updated'] === '1') {
    $actionMessage = 'The claim decision has been saved successfully.';
}

require_once dirname(__DIR__) . '/app/helpers/ui.php';

$isPending = $claim
    && ($claim['status_klaim'] ?? '') === 'Pending Verification';

fiHead('Claim details | FindIT Admin', '../public/assets');
fiAdminNav('claims');

?>

<main class="fi-main" id="main">
    <div class="fi-container">

        <a href="claims.php" class="fi-back-link">&larr; Back to claims</a>

        <?php
        fiPageHeader(
            'Campus lost & found / Claim review',
            'Claim<br><span>details.</span>',
            'Review the submitted information before making a decision.',
            $claim ? '#' . (int) $claim['id_claim'] : null,
            'Internal claim ID'
        );
        ?>

        <?php if ($errorMessage !== ''): ?>

            <?php fiAlert('danger', $errorMessage); ?>
            <a href="claims.php" class="btn btn-outline-secondary">
                Return to claims
            </a>

        <?php elseif ($claim): ?>

            <?php if ($actionMessage !== ''): ?>
                <?php fiAlert('success', $actionMessage, true); ?>
            <?php endif; ?>

            <?php if ($actionError !== ''): ?>
                <?php fiAlert('danger', $actionError); ?>
            <?php endif; ?>

            <div class="fi-review">

                <div>
                    <!-- Request overview -->
                    <section class="fi-panel" aria-labelledby="overview-heading">
                        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2 mb-3">
                            <div>
                                <p class="fi-panel-kicker">Request overview</p>
                                <h2 id="overview-heading" class="h4 mb-0">
                                    <?= fiE($claim['kode_klaim'] ?? 'Claim #' . $claim['id_claim']) ?>
                                </h2>
                            </div>

                            <?php fiBadge($claim['status_klaim'] ?? ''); ?>
                        </div>

                        <dl class="fi-fields mb-0">
                            <div class="fi-field">
                                <dt class="fi-field-label">Submitted</dt>
                                <dd class="fi-field-value">
                                    <?= fiDateTime($claim['created_at'] ?? '') ?>
                                </dd>
                            </div>

                            <div class="fi-field">
                                <dt class="fi-field-label">Last updated</dt>
                                <dd class="fi-field-value">
                                    <?= fiDateTime($claim['updated_at'] ?? '') ?>
                                </dd>
                            </div>

                            <div class="fi-field">
                                <dt class="fi-field-label">Verified by</dt>
                                <dd class="fi-field-value">
                                    <?= fiOr($claim['nama_admin'] ?? '', 'Not assigned') ?>
                                </dd>
                            </div>
                        </dl>
                    </section>

                    <!-- Compare the claimant's answers with the original item report. -->
                    <section class="fi-panel" aria-labelledby="compare-heading">
                        <p class="fi-panel-kicker">01 / Verification</p>
                        <h2 id="compare-heading" class="fi-panel-title">
                            Compare the evidence
                        </h2>

                        <div class="fi-compare">
                            <div class="fi-compare-col fi-compare-col--claim">
                                <h3 class="fi-compare-title">Claimant's answers</h3>

                                <div class="fi-field">
                                    <span class="fi-field-label">Where the item was lost</span>
                                    <p class="fi-field-value">
                                        <?= nl2br(fiOr($claim['lokasi_kehilangan'] ?? '')) ?>
                                    </p>
                                </div>

                                <div class="fi-field">
                                    <span class="fi-field-label">Last seen at</span>
                                    <p class="fi-field-value">
                                        <?= nl2br(fiOr($claim['terakhir_di_lihat'] ?? '')) ?>
                                    </p>
                                </div>

                                <div class="fi-field">
                                    <span class="fi-field-label">Distinctive features</span>
                                    <p class="fi-field-value">
                                        <?= nl2br(fiOr($claim['ciri_khusus_claim'] ?? '')) ?>
                                    </p>
                                </div>
                            </div>

                            <div class="fi-compare-col fi-compare-col--item">
                                <h3 class="fi-compare-title">Original report</h3>

                                <div class="fi-field">
                                    <span class="fi-field-label">Location found</span>
                                    <p class="fi-field-value">
                                        <?= nl2br(fiOr($claim['detail_lokasi'] ?? '', 'Not specified')) ?>
                                    </p>
                                </div>

                                <div class="fi-field">
                                    <span class="fi-field-label">General features</span>
                                    <p class="fi-field-value">
                                        <?= nl2br(fiOr($claim['ciri_umum'] ?? '')) ?>
                                    </p>
                                </div>

                                <div class="fi-field">
                                    <span class="fi-field-label">Distinctive features (private)</span>
                                    <p class="fi-field-value">
                                        <?= nl2br(fiOr($claim['ciri_khusus'] ?? '')) ?>
                                    </p>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- Reported item details -->
                    <section class="fi-panel" aria-labelledby="item-heading">
                        <p class="fi-panel-kicker">02 / Reported item</p>
                        <h2 id="item-heading" class="fi-panel-title">
                            <?= fiOr($claim['nama_barang'] ?? '', 'Item unavailable') ?>
                        </h2>
                        <?php if (!empty($claim['photo_src'])): ?>
                            <div class="fi-claim-item-photo" style="margin-bottom: 32px !important;">
                                <img
                                    src="<?= fiE($claim['photo_src']) ?>"
                                    alt="<?= fiE($claim['nama_barang'] ?? 'Reported item') ?>"
                                    loading="lazy"
                                    style="border-radius: 20px !important;">
                            </div>
                        <?php else: ?>
                            <p class="text-secondary small mb-3">No item photo available.</p>
                        <?php endif; ?>
                        <dl class="fi-fields mb-0">
                            <div class="fi-field">
                                <dt class="fi-field-label">Report ID</dt>
                                <dd class="fi-field-value">
                                    <?= $claim['kode_laporan'] !== null
                                        ? '#' . (int) $claim['kode_laporan']
                                        : 'No linked item' ?>
                                </dd>
                            </div>

                            <div class="fi-field">
                                <dt class="fi-field-label">Item status</dt>
                                <dd class="fi-field-value">
                                    <?php fiBadge($claim['status_barang'] ?? '', 'Unknown'); ?>
                                </dd>
                            </div>

                            <div class="fi-field">
                                <dt class="fi-field-label">Date found</dt>
                                <dd class="fi-field-value">
                                    <?= fiDate($claim['tanggal_ditemukan'] ?? '') ?>
                                </dd>
                            </div>
                        </dl>
                    </section>

                    <!-- Claimant contact information -->
                    <section class="fi-panel" aria-labelledby="claimant-heading">
                        <p class="fi-panel-kicker">03 / Claimant</p>
                        <h2 id="claimant-heading" class="fi-panel-title">
                            <?= fiOr($claim['name_user'] ?? '', 'Unknown student') ?>
                        </h2>

                        <dl class="fi-fields mb-0">
                            <div class="fi-field">
                                <dt class="fi-field-label">Campus email</dt>
                                <dd class="fi-field-value">
                                    <?= fiOr($claim['email_kampus'] ?? '', 'Not available') ?>
                                </dd>
                            </div>

                            <div class="fi-field">
                                <dt class="fi-field-label">Phone number</dt>
                                <dd class="fi-field-value">
                                    <?= fiOr($claim['no_telp'] ?? '', 'Not available') ?>
                                </dd>
                            </div>
                        </dl>
                    </section>
                </div>

                <aside class="fi-sticky" aria-label="Decision">

                    <?php if ($isPending): ?>

                        <!-- Show the decision form only for pending claims. -->
                        <section class="fi-panel">
                            <p class="fi-panel-kicker">04 / Admin decision</p>
                            <h2 class="h4 mb-2">Review this claim</h2>

                            <p class="text-secondary small">
                                Check the evidence before deciding. A decision cannot be
                                changed through this form afterward.
                            </p>

                            <form
                                method="POST"
                                action="claim-detail.php?id=<?= (int) $claim['id_claim'] ?>"
                                class="needs-validation"
                                novalidate>

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= fiE(generateCsrfToken()) ?>">

                                <div class="mb-3">
                                    <label for="catatan_admin" class="form-label">
                                        Admin note / decision reason
                                        <span class="fi-required" aria-hidden="true">*</span>
                                    </label>

                                    <textarea
                                        class="form-control"
                                        id="catatan_admin"
                                        name="catatan_admin"
                                        rows="4"
                                        maxlength="5000"
                                        data-counter
                                        required><?= fiE(
                                                        isset($_POST['catatan_admin'])
                                                            && is_string($_POST['catatan_admin'])
                                                            ? $_POST['catatan_admin']
                                                            : ''
                                                    ) ?></textarea>

                                    <div class="invalid-feedback">
                                        Please explain your decision.
                                    </div>

                                    <div class="form-text">
                                        Explain why the claim is approved or rejected.
                                    </div>
                                </div>

                                <div class="mb-2">
                                    <label for="lokasi_pengambilan" class="form-label">
                                        Pickup location
                                    </label>

                                    <input
                                        type="text"
                                        class="form-control"
                                        id="lokasi_pengambilan"
                                        name="lokasi_pengambilan"
                                        maxlength="100"
                                        data-required-for="approve"
                                        placeholder="Example: IT Building, Administration Office"
                                        value="<?= fiE(
                                                    isset($_POST['lokasi_pengambilan'])
                                                        && is_string($_POST['lokasi_pengambilan'])
                                                        ? $_POST['lokasi_pengambilan']
                                                        : ''
                                                ) ?>">

                                    <div class="invalid-feedback">
                                        Enter a pickup location before approving.
                                    </div>

                                    <div class="form-text">
                                        Required when approving. Not needed when rejecting.
                                    </div>
                                </div>

                                <div class="fi-decision-actions">
                                    <button
                                        type="submit"
                                        name="decision"
                                        value="approve"
                                        class="btn btn-primary"
                                        data-confirm="The student will get a pickup code and QR code. Other pending claims for this item will be rejected automatically."
                                        data-confirm-title="Approve this claim?"
                                        data-confirm-tone="success"
                                        data-confirm-label="Yes, approve">

                                        Approve claim
                                    </button>

                                    <button
                                        type="submit"
                                        name="decision"
                                        value="reject"
                                        class="btn btn-outline-danger"
                                        data-confirm="The student will be notified and will see your admin note. This cannot be undone from this form."
                                        data-confirm-title="Reject this claim?"
                                        data-confirm-tone="danger"
                                        data-confirm-label="Yes, reject">

                                        Reject claim
                                    </button>
                                </div>
                            </form>
                        </section>

                    <?php else: ?>

                        <!-- Display the saved decision when the claim is no longer pending. -->
                        <section class="fi-panel">
                            <p class="fi-panel-kicker">04 / Decision completed</p>
                            <h2 class="h4 mb-3">This claim has been reviewed</h2>

                            <p class="mb-3">
                                Current status:
                                <?php fiBadge($claim['status_klaim'] ?? ''); ?>
                            </p>

                            <dl class="fi-fields fi-fields--single mb-3">
                                <div class="fi-field">
                                    <dt class="fi-field-label">Admin note</dt>
                                    <dd class="fi-field-value">
                                        <?= nl2br(fiOr($claim['catatan_admin'] ?? '', 'No admin note')) ?>
                                    </dd>
                                </div>

                                <div class="fi-field">
                                    <dt class="fi-field-label">Pickup code</dt>
                                    <dd class="fi-field-value">
                                        <?php if (!empty($claim['kode_pengambilan'])): ?>
                                            <span class="fi-code">
                                                <?= fiE($claim['kode_pengambilan']) ?>
                                            </span>
                                        <?php else: ?>
                                            Not generated
                                        <?php endif; ?>
                                    </dd>
                                </div>

                                <div class="fi-field">
                                    <dt class="fi-field-label">Pickup location</dt>
                                    <dd class="fi-field-value">
                                        <?= fiOr($claim['lokasi_pengambilan'] ?? '', 'Not assigned') ?>
                                    </dd>
                                </div>
                            </dl>

                            <?php if (($claim['status_klaim'] ?? '') === 'Approved' && !empty($claim['kode_pengambilan'])): ?>
                                <div class="mb-3">
                                    <?php
                                    // The same QR code the student sees: it contains the pickup code.
                                    fiQrBlock(
                                        (string) $claim['kode_pengambilan'],
                                        'FindIT-' . (string) $claim['kode_pengambilan'],
                                        (string) $claim['kode_pengambilan']
                                    );
                                    ?>
                                </div>
                            <?php endif; ?>

                            <p class="small mb-0">
                                This claim can no longer be approved or rejected using this form.
                            </p>
                        </section>

                    <?php endif; ?>

                    <a
                        href="claims.php"
                        class="btn btn-outline-secondary w-100 mt-3">
                        Back to claims
                    </a>
                </aside>
            </div>

        <?php endif; ?>

    </div>
</main>

<?php fiFooter('Admin claim review'); ?>
<?php fiScripts('../public/assets'); ?>

</body>

</html>