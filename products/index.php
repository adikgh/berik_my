<?php
// Old site address on a company's own domain (bes-barmak.kz/products/...): config/app.php sends it to the menu
require_once __DIR__ . '/../config/app.php';
header('Location: /menu.php', true, 301);
