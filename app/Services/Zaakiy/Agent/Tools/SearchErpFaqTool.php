<?php

namespace App\Services\Zaakiy\Agent\Tools;

use App\Models\User;
use App\Models\ZaakiyThread;
use App\Services\Zaakiy\Agent\ZaakiyAgentTool;
use App\Services\Zaakiy\Agent\ZaakiyToolOutput;
use App\Services\Zaakiy\DTOs\ZaakiySkillResult;
use App\Services\Zaakiy\Skills\FaqSkill;
use App\Support\Branch\BranchContext;

final class SearchErpFaqTool implements ZaakiyAgentTool
{
    public function __construct(private readonly FaqSkill $faq) {}

    public function name(): string
    {
        return 'search_erp_faq';
    }

    public function statusLabel(): string
    {
        return 'Checking Baithul Madeena user guide...';
    }

    public function declaration(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Search the complete English Baithul Madeena business user guide for verified instructions on customers, properties, owner and tenant agreements, payments, billing, maintenance, reports, administration, and Zaakiy. Use this for how-to questions in English, Arabic, or Malayalam.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'topic' => ['type' => 'STRING', 'description' => 'The user\'s full how-to question or topic in English, Arabic, or Malayalam.'],
                ],
            ],
        ];
    }

    public function requiredPermissions(): array
    {
        return [];
    }

    public function isWriteProposal(): bool
    {
        return false;
    }

    public function execute(array $args, User $user, BranchContext $branch, ?ZaakiyThread $thread = null): ZaakiyToolOutput
    {
        $raw = $this->faq->run((string) ($args['topic'] ?? 'help'), $user, $branch);
        $data = $raw['data'] ?? [];
        $guides = is_array($data['guides'] ?? null) ? $data['guides'] : [];
        $modelGuides = array_map(static function (array $guide): array {
            unset($guide['workflow']);

            return $guide;
        }, $guides);
        $navigation = [];
        foreach ($guides as $guide) {
            if (is_string($guide['id'] ?? null)) {
                $navigation[] = ['label' => 'Open '.$guide['title'], 'route' => '/app/faq', 'query' => ['guide' => $guide['id']]];
            }
        }
        $workflow = $guides[0]['workflow'] ?? null;

        return new ZaakiyToolOutput(
            modelPayload: [
                'source' => $data['source'] ?? 'Business user guide',
                'instruction' => $data['instruction'] ?? 'Explain verified guide content in the user\'s language and keep UI labels in English.',
                'guides' => $modelGuides,
                'fallback' => $data['fallback'] ?? null,
            ],
            skillResult: new ZaakiySkillResult(
                intent: 'help.faq',
                subject: 'ERP User Guide',
                navigation: $navigation !== [] ? $navigation : (isset($raw['navigation']) ? [['label' => $raw['navigation']['label'], 'route' => $raw['navigation']['url'], 'query' => $raw['navigation']['query'] ?? []]] : []),
                meta: ['result_type' => 'faq', 'branch_scoped' => false],
                workflow: is_array($workflow) ? $workflow : null,
            ),
        );
    }
}
