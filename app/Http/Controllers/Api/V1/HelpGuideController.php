<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\UserGuide\BusinessGuideRepository;
use Illuminate\Http\Request;

final class HelpGuideController extends Controller
{
    public function index(Request $request, BusinessGuideRepository $guides): array
    {
        $request->validate(['search' => 'nullable|string|max:120']);
        $pages = trim((string) $request->query('search', '')) === ''
            ? $guides->all()
            : $guides->search((string) $request->query('search'), 10);

        return ['data' => array_map(
            static fn (array $page): array => array_intersect_key($page, array_flip(['id', 'title', 'summary', 'route'])),
            $pages,
        )];
    }

    public function show(string $pageId, BusinessGuideRepository $guides): array
    {
        $page = $guides->find($pageId);
        abort_unless($page !== null, 404);

        return ['data' => $page];
    }
}
