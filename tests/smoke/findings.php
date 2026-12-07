<?php
// Run inside WordPress by `wp eval-file`: the real host, the standard checks.
$findings = \Scovant\Connect\Diagnostics\Runner::standard()->run(new \Scovant\Connect\Diagnostics\WordPressHost());
$out = array();
foreach ($findings as $f) {
    $out[$f->id] = array('status' => $f->status, 'detail' => $f->detail);
}
echo wp_json_encode($out);
