<?php
declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/database.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    respond(405, ['error' => 'method_not_allowed']);
}
requireApiKey();
header('Cache-Control: no-store');

if ($method === 'GET') {
    $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100000]]);
    if ($limit === false || $offset === false) {
        respond(400, ['error' => 'invalid_pagination']);
    }
    try {
        $db = connectDatabase();
        if (!$db->query("SELECT to_regclass('public.incident_dispatch') IS NOT NULL")->fetchColumn()) {
            respond(200, ['updates' => []]);
        }
        $list = $db->prepare(
            'SELECT d.reference, d.status, d.unit, d.revision, d.updated_at
             FROM (SELECT reference FROM public.incident_reports
                   ORDER BY created_at DESC, reference DESC LIMIT :count OFFSET :start) AS incidents
             INNER JOIN public.incident_dispatch AS d USING (reference)'
        );
        $list->bindValue(':count', $limit, PDO::PARAM_INT);
        $list->bindValue(':start', $offset, PDO::PARAM_INT);
        $list->execute();
        respond(200, ['updates' => $list->fetchAll(PDO::FETCH_ASSOC)]);
    } catch (Throwable $error) {
        databaseError($error);
    }
}

$raw = file_get_contents('php://input', false, null, 0, 4097);
if ($raw === false || strlen($raw) > 4096) {
    respond(400, ['error' => 'invalid_dispatch']);
}
$data = json_decode($raw, true);
$reference = $data['reference'] ?? null;
$status = $data['status'] ?? null;
$unit = $data['unit'] ?? null;
$revision = $data['revision'] ?? null;
if (!is_string($reference) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $reference)
    || !in_array($status, ['Reported', 'Acknowledged', 'Dispatched', 'Resolved'], true)
    || !is_string($unit) || !preg_match('/^.{0,100}$/uD', $unit) || str_contains($unit, chr(0))
    || !is_int($revision) || $revision < 0 || $revision >= 2147483647) {
    respond(400, ['error' => 'invalid_dispatch']);
}
$unit = trim($unit);
if ($status === 'Dispatched' && $unit === '') {
    respond(400, ['error' => 'responder_unit_required']);
}

try {
    $db = connectDatabase();
    if (!$db->query("SELECT to_regclass('public.incident_dispatch') IS NOT NULL")->fetchColumn()) {
        $db->beginTransaction();
        $db->query("SELECT pg_advisory_xact_lock(hashtext('mdrrmo_incident_dispatch_schema'))");
        $db->exec("CREATE TABLE IF NOT EXISTS public.incident_dispatch (
            reference UUID PRIMARY KEY REFERENCES public.incident_reports(reference) ON DELETE CASCADE,
            status TEXT NOT NULL CHECK (status IN ('Reported', 'Acknowledged', 'Dispatched', 'Resolved')),
            unit TEXT NOT NULL CHECK (char_length(unit) <= 100),
            revision INTEGER NOT NULL CHECK (revision > 0),
            updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )");
        $db->commit();
    }
    $sql = $revision === 0
        ? 'INSERT INTO public.incident_dispatch (reference, status, unit, revision)
           SELECT reference, :status, :unit, 1 FROM public.incident_reports WHERE reference = :reference
           ON CONFLICT (reference) DO NOTHING'
        : 'UPDATE public.incident_dispatch SET status = :status, unit = :unit, revision = revision + 1, updated_at = NOW()
           WHERE reference = :reference AND revision = :revision';
    $write = $db->prepare($sql . ' RETURNING reference, status, unit, revision, updated_at');
    $write->bindValue(':status', $status);
    $write->bindValue(':unit', $unit);
    $write->bindValue(':reference', $reference);
    if ($revision > 0) {
        $write->bindValue(':revision', $revision, PDO::PARAM_INT);
    }
    $write->execute();
    $updated = $write->fetch(PDO::FETCH_ASSOC);
    if (!$updated) {
        respond(409, ['error' => 'incident_changed_or_missing']);
    }
    respond(200, ['dispatch' => $updated]);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    databaseError($error);
}
