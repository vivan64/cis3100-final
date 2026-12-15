<?php
// Sign-up page for sellers. New accounts always get the "user" role and the free plan.
require __DIR__ . '/../../shared/bootstrap.php';
require __DIR__ . '/../../shared/views/register_page.php';
registration_page(false);
