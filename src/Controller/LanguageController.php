<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\RefererReturnPath;
use App\Http\Request;
use App\Http\Response;
use App\Http\Session;
use App\View\ViewHelper;

/** Stores the chosen interface language in the session and returns to the previous page. */
final class LanguageController extends AbstractController
{
    public function __construct(
        ViewHelper $view,
        private readonly Session $session,
        private readonly RefererReturnPath $returnPath,
    ) {
        parent::__construct($view);
    }

    public function switch(Request $request, string $lang): Response
    {
        $this->session->setLang($lang);

        // Same-host Referer only, reduced to path + query; otherwise "/" (no open redirect).
        return Response::redirect($this->returnPath->resolve($request));
    }
}
