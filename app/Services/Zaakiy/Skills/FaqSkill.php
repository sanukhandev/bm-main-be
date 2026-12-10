<?php

namespace App\Services\Zaakiy\Skills;

use App\Models\User;
use App\Services\UserGuide\BusinessGuideRepository;
use App\Services\Zaakiy\ZaakiySkill;
use App\Support\Branch\BranchContext;

class FaqSkill implements ZaakiySkill
{
    public function __construct(private readonly BusinessGuideRepository $guides) {}

    public function matches(string $message): bool
    {
        return preg_match('/faq|frequently asked|how do i|how can i|how to|where do i|what is|steps|help|user guide|manual|support|can i|كيف|أين|اشرح|طريقة|دليل|مساعدة|ما هو|എങ്ങനെ|എവിടെ|വഴി|സഹായം|എന്താണ്|വിവരണം|നിർദ്ദേശം/iu', $message) === 1;
    }

    public function run(string $message, User $user, BranchContext $branch): array
    {
        $pages = $this->guides->search($message);

        return [
            'skill' => 'faq',
            'data' => [
                'source' => 'Baithul Madeena business user guide',
                'instruction' => 'The retrieved guide is written in English. Explain it in the language used by the user (English, Arabic, or Malayalam), keep field labels in English, and use only the verified guide content. For live branch data, use an authorized ERP data skill instead.',
                'guides' => $pages,
                'fallback' => $pages === [] ? 'No matching guide page was found. Open Help to browse the business guide or ask a more specific question.' : null,
            ],
            'navigation' => ['label' => 'Open Help & User Guide', 'url' => '/app/faq', 'query' => $pages === [] ? [] : ['guide' => $pages[0]['id']]],
        ];
    }
}
