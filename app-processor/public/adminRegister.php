<?php
// Sign-up page for admin applicants. They start as "pending" until an approved admin says yes.
require __DIR__ . '/../../shared/bootstrap.php';
require __DIR__ . '/../../shared/views/register_page.php';
registration_page(true);
