<?php

use App\Http\Controllers\DocsController;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;

test('quick start guide is discovered and rendered on the docs page', function () {
    $response = $this->get(route('docs', ['doc' => DocsController::QUICK_START_DOC_PATH]));

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docs/show')
            ->where('currentDoc.path', DocsController::QUICK_START_DOC_PATH)
            ->where('currentDoc.title', 'Guide de démarrage rapide')
            ->where('documents.0.path', 'docs/README.md')
            ->where('documents.1.path', DocsController::QUICK_START_DOC_PATH)
            ->where('htmlContent', fn (string $html): bool => str_contains($html, 'Création du projet')
                && str_contains($html, 'Installation du SDK')
                && str_contains($html, 'Installation des Skills')
                && str_contains($html, 'npx -y @hacp0012/zenbase-skills')
                && str_contains($html, 'zenbase-skills.zip')
                && str_contains($html, 'serveur MCP')
                && str_contains($html, 'Autres utilitaires et configurations'))
        );
});

test('quick start endpoint returns the restructured markdown in strict sequential order', function () {
    $expectedMarkdown = (string) File::get(base_path(DocsController::QUICK_START_DOC_PATH));

    $response = $this->getJson(route('docs.quick_start'));

    $response->assertOk()
        ->assertJsonStructure([
            'title',
            'path',
            'updated_at',
            'rawMarkdown',
            'htmlContent',
            'headings' => [
                ['level', 'text', 'id'],
            ],
        ])
        ->assertJsonPath('title', 'Guide de démarrage rapide')
        ->assertJsonPath('path', DocsController::QUICK_START_DOC_PATH)
        ->assertJsonPath('rawMarkdown', $expectedMarkdown);

    $htmlContent = (string) $response->json('htmlContent');

    $orderedIds = [
        'id="1-creation-du-projet"',
        'id="2-installation-du-sdk"',
        'id="3-installation-des-skills"',
        'id="4-installation-et-configuration-du-serveur-mcp"',
        'id="5-autres-utilitaires-et-configurations"',
    ];

    $previousPos = -1;
    foreach ($orderedIds as $anchor) {
        $pos = strpos($htmlContent, $anchor);
        expect($pos)->not->toBeFalse()
            ->and($pos)->toBeGreaterThan($previousPos);
        $previousPos = (int) $pos;
    }

    expect($htmlContent)
        ->toContain('npx -y @hacp0012/zenbase-skills')
        ->toContain('zenbase-skills.zip')
        ->toContain('/docs?doc=docs%2Fmcp-server.md');
});
