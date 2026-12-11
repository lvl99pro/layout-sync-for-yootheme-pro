<?php

// Creates (or with `delete`, removes) the Joomla article `lse2e-page` used by tests/e2e/joomla.sh.
// Builder JSON in `fulltext`, as YOOtheme's page controller stores it. Prepared statements.
require '/var/www/html/configuration.php';
$c = new JConfig();
$db = new mysqli($c->host, $c->user, $c->password, $c->db);
$db->set_charset('utf8mb4');
$p = $c->dbprefix;
$alias = 'lse2e-page';

$del = $db->prepare("DELETE FROM {$p}content WHERE alias = ?");
$del->bind_param('s', $alias);
$del->execute();
if (($argv[1] ?? '') === 'delete') {
    echo "deleted\n";
    exit;
}

$layout = '<!-- ' . json_encode(['type' => 'layout', 'children' => [[
    'type' => 'section', 'name' => 'E2E Section', 'props' => (object) ['style' => 'default'],
    'children' => [['type' => 'row', 'children' => [['type' => 'column', 'props' => (object) ['width_medium' => '1-1'],
        'children' => [['type' => 'text', 'props' => (object) ['content' => '<p>E2E text v1</p>']]]]]]],
]]], JSON_UNESCAPED_SLASHES) . ' -->';
$title = 'LS E2E Page';
$now = gmdate('Y-m-d H:i:s');
$ins = $db->prepare("INSERT INTO {$p}content
    (title, alias, introtext, `fulltext`, state, catid, created, created_by, modified, publish_up,
     images, urls, attribs, metakey, metadesc, metadata, access, language, version)
    VALUES (?, ?, '', ?, 1, 2, ?, 0, ?, ?, '{}', '{}', '{}', '', '', '{}', 1, '*', 1)");
$ins->bind_param('ssssss', $title, $alias, $layout, $now, $now, $now);
$ins->execute();
echo "article {$db->insert_id}\n";
