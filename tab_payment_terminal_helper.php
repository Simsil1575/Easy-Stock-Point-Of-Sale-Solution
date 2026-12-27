<?php

require_once __DIR__ . '/terminal_helper.php';

/** Resolve terminal for tab payment / transfer POST (device MAC + optional tab inheritance). */
function tab_payment_resolve_terminal(PDO $db, array $post, ?array $tabRow = null): array
{
    ensureTerminalSchema($db);
    $terminal = resolveOperationalTerminal($db, $post);

    return mergeTerminalFromTabRow($terminal, $tabRow, $db);
}

function tab_payment_require_terminal(array $terminal, int $tabId): void
{
    abortIfTerminalMissing($terminal, 'view-tab.php?id=' . $tabId);
}
