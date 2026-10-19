<?php
declare(strict_types=1);

// Rebuild missing chat cost contributions. This never changes wallet balances.
$container = require dirname(__DIR__) . '/bootstrap/app.php';
$db = $container->get(Doctrine\ORM\EntityManagerInterface::class)->getConnection();
$store = $container->get(AgentWork\Infrastructure\Persistence\MissionStore::class);
$apply = in_array('--apply', $argv, true);
$conversation = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--conversation=')) { $conversation = substr($arg, strlen('--conversation=')); }
}
if ($apply && (!$conversation || !\Ramsey\Uuid\Uuid::isValid($conversation))) {
    throw new InvalidArgumentException('--apply requires one explicit --conversation=<uuid>.');
}
$count = 0;
foreach ($db->fetchFirstColumn("SELECT id FROM agent_work_record WHERE kind = 'mission'") as $id) {
    $row = $store->get($id);
    $p = $row['payload'];
    if ($conversation !== null && ($p['conversation_id'] ?? null) !== $conversation) { continue; }
    if (!isset($p['conversation_id'], $p['charged_credits'])) { continue; }
    $net = max(0, (float) $p['charged_credits'] - (float) ($p['refunded_credits'] ?? 0));
    if (abs($net - (float) ($p['conversation_cost_projected'] ?? 0)) < 0.00000000001) { continue; }
    if ($apply) { $store->save($row); }
    ++$count;
}
echo ($apply ? 'Reconciled' : 'Pending') . " mission cost contributions: $count\n";
