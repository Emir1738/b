<?php
// Public sitemap entry point; the shared backend emits XML and exits.
$_GET['api'] = 'sitemap';
require __DIR__ . '/encyclopedia.php';
