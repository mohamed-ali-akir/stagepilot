<?php

namespace App\Services\Hooks;

use App\Enums\ExperienceRole;
use App\Models\Company;
use App\Models\Experience;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Free option, no AI at all: builds the hook from a sentence really found on the company's site
 * and from the student's own experience. Honest by construction, a bit more generic than an AI.
 *
 * 1. find the sentence of the site that best describes a digital activity (it becomes the proof),
 * 2. deduce the field of activity from that sentence,
 * 3. pick the student's experience that shares the most words with the site.
 */
class TemplateHookGenerator implements HookGenerator
{
    /** pattern found in the site's sentence => field of activity used in the hook (same key word, so the hook "uses" the proof) */
    private const FIELDS = [
        '/e-?commerce|boutiques? en ligne/iu' => 'la création de sites e-commerce',
        '/applications? mobiles?/iu' => 'le développement d\'applications mobiles',
        '/\berp\b.*m[ée]tiers?|m[ée]tiers?.*\berp\b/iu' => 'les ERP et les logiciels métier',
        '/logiciels? de gestion|gestion commerciale/iu' => 'les logiciels de gestion',
        '/logiciels? m[ée]tiers?|applications? m[ée]tiers?/iu' => 'les logiciels métier',
        '/logiciels? sur mesure|applications? sur mesure/iu' => 'les logiciels sur mesure',
        '/cr[ée]ation de sites?|sites? (internet|web) (sur mesure|vitrines?)|sites? vitrines?/iu' => 'la création de sites internet',
        '/cybers[ée]curit[ée]/iu' => 'la cybersécurité',
        '/infog[ée]rance|maintenance informatique|parcs? informatiques?|r[ée]seaux informatiques/iu' => 'la maintenance informatique',
        '/h[ée]bergement|\bcloud\b/iu' => 'l\'hébergement et le cloud',
        '/intelligence artificielle/iu' => 'l\'intelligence artificielle',
        '/automatisation|automatisme|informatique industrielle/iu' => 'l\'informatique industrielle et l\'automatisation',
        '/(traitement|analyse|exploitation|gestion) (des |de )?donn[ée]es|\bdata\b/iu' => 'l\'exploitation des données',
        '/num[ée]rique/iu' => 'le numérique',
        '/digital/iu' => 'le digital',
        '/informatique/iu' => 'l\'informatique',
    ];

    /** Privacy notices, cookies, legal pages: they talk about "vos données" but say nothing about the company's job. */
    private const LEGAL_TEXT = '/\bcnil\b|rgpd|gdpr|cookies?|donn[ée]es personnelles|mentions l[ée]gales|confidentialit[ée]|droit d.acc[eè]s|vous opposer|rectifier|h[ée]berg[ée] par/iu';

    /**
     * What an organization outside IT calls itself on its site, singular only (« votre hôpital », never « votre
     * hôpitaux »). Every noun has 5 letters or more, so HookVerifier sees the hook use the proof.
     */
    private const ORGANIZATIONS = '/\b(centre hospitalier|h[ôo]pital|clinique|mairie|commune|collectivit[ée]|m[ée]tropole|agglom[ée]ration'
        .'|[ée]tablissement|coll[èe]ge|lyc[ée]e|[ée]cole|universit[ée]|usine|entrep[ôo]t|cabinet|laboratoire|association|fondation'
        .'|banque|pharmacie)\b/iu';

    public function __construct(private HookRules $rules = new HookRules) {}

    public function propose(User $user, Company $company, string $siteText): HookProposal|string
    {
        // the IT department of a hospital or a town hall: its site says what the organization does, never that
        // it works « dans l'informatique »
        $itDepartment = HookPrompt::targetsItDepartment($user, $company);
        $best = $itDepartment ? $this->organizationSentence($siteText) : $this->bestSentence($siteText);
        if ($best === null) {
            // not "irrelevant": this simple engine just could not describe it, the student will
            return 'aucune phrase du site exploitable automatiquement : écris l\'accroche toi-même';
        }

        $experience = $this->closestExperience($user, $siteText);
        if ($experience === null) {
            return 'aucune expérience renseignée dans le profil';
        }

        $proposal = new HookProposal;
        $proposal->relevant = true;
        $proposal->reason = '';
        $proposal->hook = isset($best['noun']) ? $this->itDepartmentSentence($best['noun'], $experience) : $this->sentence($best['field'], $experience);
        $proposal->excerpt = $best['sentence'];
        $proposal->url = $best['url'];

        return $proposal;
    }

    /**
     * @return array{sentence: string, url: string, field: string}|null
     */
    public function bestSentence(string $siteText): ?array
    {
        $best = null;
        foreach ($this->usableSentences($siteText) as [$url, $sentence]) {
            $sentenceWords = $this->rules->significantWords($sentence);
            foreach (array_values(self::FIELDS) as $rank => $field) {
                $pattern = array_keys(self::FIELDS)[$rank];
                // the field must share a key word with the sentence, otherwise HookVerifier would refuse the hook
                if (preg_match($pattern, $sentence) && array_intersect($this->rules->significantWords($field), $sentenceWords)) {
                    // a more specific field (earlier in the list) wins, then the first page (home)
                    if ($best === null || $rank < $best['rank']) {
                        $best = ['sentence' => $sentence, 'url' => $url, 'field' => $field, 'rank' => $rank];
                    }
                    break;
                }
            }
        }

        return $best ? ['sentence' => $best['sentence'], 'url' => $best['url'], 'field' => $best['field']] : null;
    }

    /**
     * For the IT department of an organization outside IT: the first sentence of the site that names what the
     * organization is (« notre hôpital », « la mairie »...). The noun goes into the hook, so the hook uses the proof.
     *
     * @return array{sentence: string, url: string, noun: string}|null
     */
    public function organizationSentence(string $siteText): ?array
    {
        foreach ($this->usableSentences($siteText) as [$url, $sentence]) {
            if (preg_match(self::ORGANIZATIONS, $sentence, $match)) {
                return ['sentence' => $sentence, 'url' => $url, 'noun' => mb_strtolower($match[1])];
            }
        }

        return null;
    }

    /**
     * Sentences of the site long enough to describe something, legal notices left out.
     *
     * @return \Generator<int, array{string, string}>
     */
    private function usableSentences(string $siteText): \Generator
    {
        foreach ($this->sections($siteText) as $url => $text) {
            foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [] as $sentence) {
                $sentence = trim($sentence);
                $length = mb_strlen($sentence);
                if ($length < 40 || $length > 200 || str_word_count(Str::ascii($sentence)) < 6 || mb_strtoupper($sentence) === $sentence
                    || preg_match(self::LEGAL_TEXT, $sentence)) {
                    continue;
                }
                yield [$url, $sentence];
            }
        }
    }

    public function closestExperience(User $user, string $siteText): ?Experience
    {
        $siteWords = array_flip($this->words($siteText));

        return $user->experiences
            ->sortByDesc(fn (Experience $e) => [
                count(array_filter($this->words($e->title.' '.$e->description.' '.$e->technologies), fn ($w) => isset($siteWords[$w]))),
                $e->in_production,
                $e->ended_at->timestamp ?? PHP_INT_MAX,
            ])
            ->first();
    }

    public function sentence(string $field, Experience $experience): string
    {
        return $this->withExperience("Votre activité dans {$field} m'intéresse particulièrement", $experience);
    }

    /** Never says the organization has an IT department or particular tools: only that some IT keeps it running. */
    public function itDepartmentSentence(string $noun, Experience $experience): string
    {
        return $this->withExperience("L'informatique qui fait fonctionner votre {$noun} au quotidien m'intéresse particulièrement", $experience);
    }

    /**
     * The opening, then the experience with as many details as HookRules accepts (350 characters): technologies,
     * then the organization, are left out of a sentence that would be too long.
     */
    private function withExperience(string $opening, Experience $experience): string
    {
        $work = $experience->role === ExperienceRole::Team ? 'en équipe' : 'en autonomie';
        $title = 'mon expérience « '.Str::lower(Str::limit($experience->title, 60, '')).' »';
        $organization = $experience->organization ? ' chez '.Str::limit($experience->organization, 60, '') : '';
        $technologies = $experience->technologies ? ' ('.Str::limit($experience->technologies, 60, '').')' : '';

        foreach ([$title.$organization.$technologies, $title.$organization, $title] as $what) {
            $sentence = "{$opening}, et j'aimerais y mettre en pratique ce que j'ai appris en travaillant {$work} lors de {$what}.";
            if (mb_strlen($sentence) <= 350) {
                break;
            }
        }

        return $sentence;
    }

    /** @return array<string, string> url => text, from the "=== URL : ... ===" sections */
    private function sections(string $siteText): array
    {
        preg_match_all('/=== URL : (\S+) ===\n(.*?)(?=\n\n=== URL : |\z)/s', $siteText, $matches, PREG_SET_ORDER);
        $sections = [];
        foreach ($matches as $match) {
            $sections[$match[1]] = $match[2];
        }

        return $sections;
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        preg_match_all('/[a-z0-9]{4,}/', strtolower(Str::ascii($text)), $matches);

        return array_values(array_unique($matches[0]));
    }
}
