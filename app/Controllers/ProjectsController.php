<?php

namespace App\Controllers;

/**
 * Legacy URLs. Projects became Searches, and the new-dataset wizard became the home composer.
 */
class ProjectsController extends AppController
{
    public function index(): string
    {
        return $this->redirectTo('/searches');
    }

    public function add(): string
    {
        return $this->redirectTo('/');
    }
}
