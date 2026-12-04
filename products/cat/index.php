<?php
// Old category link on a company's own domain (bes-barmak.kz/products/cat/?id=1, printed QR codes):
// config/app.php sends it to the same category of the menu (/menu.php?k=<id>)
require_once __DIR__ . '/../../config/app.php';
header('Location: /menu.php', true, 301);
