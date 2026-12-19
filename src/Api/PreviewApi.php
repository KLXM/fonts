<?php

namespace Klxm\Fonts\Api;

use Klxm\Fonts\Fonts;
use Override;
use Redaxo\Core\ApiFunction\ApiFunction;
use Redaxo\Core\ApiFunction\AsApiFunction;
use Redaxo\Core\ApiFunction\Result;
use Redaxo\Core\Core;
use Redaxo\Core\Http\Response;
use Redaxo\Core\Security\BackendLogin;

use const PHP_SESSION_ACTIVE;

/**
 * Sample of a font for the live preview (search on System › Fonts, style editors): one woff2 file (latin, regular)
 * from the own server – fetched through the proxy, never by the browser. Admins only, also on the website (backend
 * session, e.g. the style editor of fluid).
 *
 * @internal
 */
#[AsApiFunction(Fonts::PREVIEW_API)]
final class PreviewApi extends ApiFunction
{
    protected bool $published = true;
    protected bool $requiresCsrfProtection = false;

    #[Override]
    public function execute(): Result
    {
        $user = Core::isBackend() ? Core::getUser() : BackendLogin::createUser();
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        $file = $user?->admin ? Fonts::previewFile((string) ($_GET['font'] ?? '')) : null;
        if (null === $file) {
            Response::cleanOutputBuffers();
            http_response_code(null === $user ? 403 : 404);
            exit;
        }
        header('Cache-Control: private, max-age=604800');
        header('X-Content-Type-Options: nosniff');
        Response::sendFile($file, 'font/woff2');
        exit;
    }
}
