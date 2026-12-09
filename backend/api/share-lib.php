<?php
/** Partilhas temporárias: token público para ler (só leitura) uma ideia ou um item do Teacher até expirar. */
function shEnsure(PDO $db) {
    if (!$db->query("SELECT to_regclass('public.shares')")->fetchColumn()) {
        $db->exec("CREATE TABLE IF NOT EXISTS shares (token VARCHAR(40) PRIMARY KEY, user_id INTEGER REFERENCES users(id) ON DELETE CASCADE,
            kind VARCHAR(8) NOT NULL, ref_id INTEGER NOT NULL, expires_at TIMESTAMP NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
        $db->exec('CREATE INDEX IF NOT EXISTS shares_exp ON shares (expires_at)');
    }
}
/** Devolve a linha da partilha se ainda for válida; null se não existir; false se já expirou. */
function shResolve(PDO $db, string $token) {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) return null;
    shEnsure($db);
    $st = $db->prepare('SELECT *, (expires_at < NOW()) AS expired, EXTRACT(EPOCH FROM (expires_at - NOW())) AS secs FROM shares WHERE token = ?'); $st->execute([$token]); $r = $st->fetch();
    if (!$r) return null;
    if (in_array($r['expired'], [true, 't', 'true', '1', 1], true)) { $db->prepare('DELETE FROM shares WHERE token = ?')->execute([$token]); return false; }
    return $r;
}
