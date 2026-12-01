<?php

// Vercel Serverless PHP entrypoint — normalize SCRIPT_NAME so Symfony/Laravel doesn't strip `/api` as baseUrl
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

require __DIR__.'/../public/index.php';
