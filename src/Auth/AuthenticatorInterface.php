<?php

namespace GlpiPlugin\Gdrivestorage\Auth;

use Google\Client;

interface AuthenticatorInterface
{
    public function configureClient(Client $client): void;

    public function getName(): string;
}
