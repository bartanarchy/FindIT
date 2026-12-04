-- One-time clean-up: remove the photos of items that are already Claimed.
-- (From now on admin/claim-detail.php does this by itself when a claim is approved.)
-- Safe to run more than once. The photo cannot be recovered afterwards, except from an older backup.

UPDATE public.item
SET photo_url = NULL
WHERE status_barang = 'Claimed'
  AND photo_url IS NOT NULL;

-- Optional, to give the freed space back (briefly locks the table; run when nobody is using the site):
-- VACUUM (FULL, ANALYZE) public.item;
