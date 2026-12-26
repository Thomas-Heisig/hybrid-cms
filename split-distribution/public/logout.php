<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Methode nicht erlaubt.');
}

try {
    splitSiteInstance();
    checkCsrf();
    if (splitCurrentUser() === null) {
        redirect('login.php');
    }
    endSession();
    redirect('index.php');
} catch (Throwable $error) {
    splitHttpError($error);
}
