<?php

// Removes the "LS …" custom scripts that tests/e2e/ui-conflict.sh adds to the theme config of
// template style 13, keeping everything else byte-for-byte as YOOtheme encodes it.
require '/var/www/html/configuration.php';
$c = new JConfig();
$db = new mysqli($c->host, $c->user, $c->password, $c->db);
$db->set_charset('utf8mb4');
$table = $c->dbprefix . 'template_styles';
$id = 13;

$get = $db->prepare("SELECT params FROM {$table} WHERE id = ?");
$get->bind_param('i', $id);
$get->execute();
$params = json_decode((string) $get->get_result()->fetch_column(), true) ?: [];
$config = json_decode((string) ($params['config'] ?? ''), true) ?: [];
$scripts = $config['scripts'] ?? [];
$kept = array_values(array_filter($scripts, fn($s) => !str_starts_with((string) ($s['service_title'] ?? ''), 'LS ')));
if (count($kept) === count($scripts)) {
    echo "removed 0\n";
    exit;
}

$config['scripts'] = $kept;
$params['config'] = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$json = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$set = $db->prepare("UPDATE {$table} SET params = ? WHERE id = ?");
$set->bind_param('si', $json, $id);
$set->execute();
echo 'removed ' . (count($scripts) - count($kept)) . "\n";
