<?php

namespace App\Services\Ai;

use App\Enums\AiAction;
use App\Enums\AiConversationKind;
use App\Models\AiConversation;
use App\Models\Document;
use App\Models\LegalCase;
use App\Models\LegalSource;
use App\Models\LegalSourceSection;
use App\Services\Ai\Legal\LegalLibrary;
use App\Services\Ai\Legal\LegalLibraryIndex;
use App\Services\Ai\Legal\ProvisionGuard;
use App\Services\Documents\DocumentAccess;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds what the model reads for one turn (Phase 10, docs/LEGAL_AI.md).
 *
 * General: library sections the question names and the library passages
 * (acts and judgments) that match the question best — public, sourced text —
 * plus what the library knows about the status of the acts it names (repealed,
 * or only an official link without text). Case: the
 * case record, its acts, hearings, notes, the list of documents the user may
 * open and the most relevant passages of those documents. Document: that
 * document's text (relevant passages, or its beginning for a summary).
 * Everything comes through PracticeAccess / DocumentAccess with the user's
 * practice context; nothing from another case or practice is ever read.
 */
class AiGroundingBuilder
{
    private const EXCERPT = 300;

    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly DocumentAccess $documents,
        private readonly DocumentIndex $index,
        private readonly LegalLibrary $library,
        private readonly LegalLibraryIndex $libraryIndex,
        private readonly ProvisionGuard $guard,
    ) {}

    /**
     * @param  array<string, string>  $params
     * @param  ?string  $language  the answer language of this turn (see AiPrompts::forTurn); the chat's by default
     */
    public function build(AiConversation $conversation, ?PracticeContext $context, string $question, ?AiAction $action, array $params, ?string $content = null, ?string $language = null): AiGrounding
    {
        return match ($conversation->kind) {
            AiConversationKind::Case => $this->forCase($conversation, $this->requireContext($context), $question, $action),
            AiConversationKind::Document => $this->forDocument($conversation, $this->requireContext($context), $question, $action),
            default => $this->forGeneral($conversation, $question, $action, $params, $content, $language ?? (string) $conversation->language),
        };
    }

    /**
     * @param  array<string, string>  $params
     * @param  ?string  $content  what the user typed (without a prepared task's instruction)
     */
    private function forGeneral(AiConversation $conversation, string $question, ?AiAction $action, array $params, ?string $content, string $language): AiGrounding
    {
        // A provision whose text the library does not hold is never described by the model.
        $asked = $action === null ? $question : $content;
        $guard = $this->guard->check($asked, $action, $params, AiPrompts::resolve($language, $asked));
        if ($guard['direct'] !== null) {
            return new AiGrounding('', [], false, null, fn () => [], $guard['direct']);
        }

        $sections = $this->library->sectionsMentionedIn($question);
        $notes = $guard['notes'];
        if ($action === AiAction::ExplainLaw) {
            $act = $this->library->findAct($params['act'] ?? null);
            $section = $act !== null ? $this->library->findSection($act, (string) ($params['section'] ?? '')) : null;
            if ($section !== null) {
                $sections = [['act' => $act, 'section' => $section], ...array_filter($sections, fn ($s) => $s['section']->id !== $section->id)];
            } else {
                $notes[] = 'The reference library has no text for '.($params['act'] ?? '').' section '.($params['section'] ?? '')
                    .'. Say clearly that it was not found in the library, explain only in general terms and mark every reference as not verified.';
            }
        }
        foreach ($this->library->actsMentionedIn($question.' '.($params['act'] ?? '')) as $act) {
            $notes = [...$notes, ...$this->statusNotes($act)];
        }

        $parts = [];
        $sources = [];
        $labels = [];
        foreach ($sections as $i => ['act' => $act, 'section' => $section]) {
            [$part, $source] = $this->librarySection($act, $section, $i + 1);
            $parts[] = $part;
            $sources[] = $source;
            $labels[$i + 1] = self::label($act, $section);
        }

        // Retrieval: the library passages that match the question best (none when nothing matches well).
        $mode = null;
        if (trim($question) !== '') {
            $search = $this->libraryIndex->search($question, (int) config('legalworkspace.ai.library.passages', 4), [
                'user_id' => $conversation->user_id, 'conversation_id' => $conversation->id,
            ]);
            $mode = $search['mode'] !== 'none' ? $search['mode'] : null;
            $given = array_map(fn ($s) => $s['section']->id, $sections);
            $used = mb_strlen(implode("\n\n", $parts));
            foreach ($search['passages'] as $passage) {
                if ($passage['section'] !== null && in_array($passage['section']->id, $given, true)) {
                    continue;
                }
                if ($used + mb_strlen($passage['content']) > $this->budget()) {
                    break;
                }
                $used += mb_strlen($passage['content']);
                [$part, $source] = $this->libraryPassage($passage['source'], $passage['section'], $passage['content'], count($parts) + 1);
                $parts[] = $part;
                $sources[] = $source;
                $labels[count($parts)] = self::label($passage['source'], $passage['section']);
                if ($passage['source']->kind === LegalSource::KIND_ACT) {
                    $notes = [...$notes, ...$this->statusNotes($passage['source'])];
                }
            }
        }

        if ($parts === [] && $notes === []) {
            return AiGrounding::none();
        }

        return new AiGrounding(
            $this->compose(array_filter([
                $parts !== [] ? 'LEGAL REFERENCE LIBRARY (sourced texts imported by the administrator; rely on these and name the one each point comes from). '
                    .'After each point write the label of the text it comes from in square brackets, exactly as given, for example [Library 1]. '
                    ."The application puts the full title and citation in place of the label, so do not write case names or citations yourself, and cite no judgment that is not among these texts:\n".implode("\n\n", $parts) : null,
                $notes !== [] ? 'NOTE: '.implode(' ', array_unique($notes)) : null,
            ])),
            $sources,
            false,
            $mode,
            fn () => [],
            null,
            $labels,
        );
    }

    /**
     * How the application writes a library text the model cited by its label.
     *
     * @return array{full: string, short: string}
     */
    private static function label(LegalSource $entry, ?LegalSourceSection $section): array
    {
        if ($section !== null) {
            $reference = "Section {$section->number} of {$entry->title}";

            return ['full' => $reference, 'short' => $reference];
        }
        $citation = ($entry->citations ?? [])[0] ?? $entry->case_number;

        return ['full' => $citation !== null ? "{$entry->title}, {$citation}" : $entry->title, 'short' => $citation ?? $entry->title];
    }

    /** @return list<string> what the model must say about the act's status */
    private function statusNotes(LegalSource $act): array
    {
        $notes = [];
        if ($act->isRepealed()) {
            $notes[] = $act->title.' has been repealed'
                .($act->repealed_on ? ' with effect from '.$act->repealed_on->toDateString() : '')
                .($act->repealed_by ? ' by '.$act->repealed_by : '')
                .'. Say this whenever you refer to it, and that it still matters only for matters saved by the repealing law.';
        }
        if (! $act->hasText()) {
            $notes[] = 'The reference library has no text of '.$act->title.' (only the link to its official publication: '.$act->source_url
                .'). Do not state or quote the wording of any of its sections: say that the library does not hold its text, give that link, and mark any reference to it "(not verified)".';
        }

        return $notes;
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function libraryPassage(LegalSource $entry, ?LegalSourceSection $section, string $content, int $n): array
    {
        if ($section !== null) {
            $label = 'Section '.$section->number;
            $head = "{$entry->title} — {$label}";
        } else {
            $label = ($entry->citations ?? [])[0] ?? $entry->case_number ?? ($entry->court ?? 'Judgment');
            $head = $entry->title.' ('.implode('; ', array_filter([
                ($entry->citations ?? [])[0] ?? $entry->case_number,
                $entry->court,
                $entry->decided_on ? 'decided '.$entry->decided_on->toDateString() : null,
            ])).')';
        }

        return [
            "[Library {$n}] {$head}\nSource: {$entry->source_url}\n{$content}",
            ['type' => 'library', 'uuid' => $entry->uuid, 'title' => $entry->title, 'label' => $label, 'excerpt' => Str::limit($content, self::EXCERPT), 'url' => $entry->source_url],
        ];
    }

    private function forCase(AiConversation $conversation, PracticeContext $context, string $question, ?AiAction $action): AiGrounding
    {
        /** @var LegalCase $case */
        $case = $this->practice->cases($context)->whereKey($conversation->case_id)->firstOrFail();
        $budget = $this->budget();
        $documents = $this->caseDocuments($context, $case);

        $record = $this->caseRecord($case);
        $acts = $case->acts()->orderBy('position')->get();
        $hearings = $case->hearings()->orderByDesc('hearing_date')->limit(10)->get();
        $notes = $case->notes()->latest()->limit(10)->get(['body', 'created_at']);

        $sections = [];
        foreach ($acts as $act) {
            foreach (preg_split('/\s*,\s*/u', (string) $act->sections) ?: [] as $number) {
                $libraryAct = $number !== '' ? $this->library->findAct($act->act) : null;
                $section = $libraryAct !== null ? $this->library->findSection($libraryAct, $number) : null;
                if ($section !== null && count($sections) < 4) {
                    $sections[$section->id] = ['act' => $libraryAct, 'section' => $section];
                }
            }
        }
        foreach ($this->library->sectionsMentionedIn($question) as $item) {
            $sections[$item['section']->id] ??= $item;
        }

        $parts = ["CASE RECORD:\n".$record];
        if ($acts->isNotEmpty()) {
            $parts[] = "ACTS AND SECTIONS OF THE CASE:\n".$acts->map(fn ($a) => '- '.$a->act.($a->sections ? ' — sections '.$a->sections : ''))->implode("\n");
        }
        if ($hearings->isNotEmpty()) {
            $parts[] = "HEARINGS (latest first):\n".$hearings->map(fn ($h) => '- '.$h->hearing_date?->toDateString()
                .' · '.($h->status?->value ?? '').($h->purpose ? ' · purpose: '.$h->purpose : '')
                .($h->outcome ? ' · outcome: '.Str::limit($h->outcome, 300) : '')
                .($h->adjournment_reason ? ' · adjourned: '.$h->adjournment_reason : ''))->implode("\n");
        }
        if ($notes->isNotEmpty()) {
            $parts[] = "CASE NOTES (latest first):\n".$notes->map(fn ($n) => '- '.$n->created_at?->toDateString().': '.Str::limit((string) $n->body, 500))->implode("\n");
        }
        $parts[] = "DOCUMENTS OF THE CASE:\n".($documents->isEmpty() ? '- none' : $documents->map(fn (Document $d) => '- '.$d->title.' ('.$d->category?->value.')')->implode("\n"));

        $sources = [['type' => 'case', 'uuid' => $case->uuid, 'title' => $case->title, 'label' => $case->case_number, 'excerpt' => null]];
        $n = 0;
        foreach ($sections as ['act' => $act, 'section' => $section]) {
            [$part, $source] = $this->librarySection($act, $section, ++$n);
            $parts[] = "LEGAL REFERENCE LIBRARY:\n".$part;
            $sources[] = $source;
        }

        $used = mb_strlen(implode("\n\n", $parts));
        $search = $this->index->search($documents, $question, (int) config('legalworkspace.ai.case_passages', 6), [
            'user_id' => $context->user->id, 'case_id' => $case->id, 'conversation_id' => $conversation->id,
        ]);
        $passages = [];
        $partial = false;
        foreach ($search['passages'] as $passage) {
            $text = $passage['chunk']->content;
            if ($used + mb_strlen($text) > $budget) {
                $partial = true;
                break;
            }
            $used += mb_strlen($text);
            $label = 'Passage '.(count($passages) + 1);
            $passages[] = "[{$label}] from \"{$passage['document']->title}\":\n{$text}";
            $sources[] = ['type' => 'document', 'uuid' => $passage['document']->uuid, 'title' => $passage['document']->title, 'label' => $label, 'excerpt' => Str::limit($text, self::EXCERPT)];
        }
        if ($passages !== []) {
            $parts[] = "RELEVANT PASSAGES FROM THE CASE DOCUMENTS:\n".implode("\n\n", $passages);
        }

        return new AiGrounding(
            $this->compose($parts),
            $sources,
            $partial,
            $search['mode'],
            fn () => $this->documentTexts($documents),
        );
    }

    private function forDocument(AiConversation $conversation, PracticeContext $context, string $question, ?AiAction $action): AiGrounding
    {
        /** @var Document $document */
        $document = $this->documents->documents($context)->whereKey($conversation->document_id)->with('legalCase:id,uuid,title')->firstOrFail();
        $text = $this->index->text($document);
        if ($text === null) {
            ApiAbort::with(__('ai.document_no_text'), 'ai_document_no_text', 422);
        }
        $budget = $this->budget();
        $header = "DOCUMENT: \"{$document->title}\" (".$document->category?->value.')'
            .($document->legalCase ? ' of the case "'.$document->legalCase->title.'"' : '');
        $sources = [];
        $mode = null;

        if ($action?->readsWholeDocument() || trim($question) === '') {
            $partial = mb_strlen($text) > $budget;
            $body = 'DOCUMENT TEXT'.($partial ? ' (beginning only; the document is longer)' : '').":\n".mb_substr($text, 0, $budget);
            $sources[] = ['type' => 'document', 'uuid' => $document->uuid, 'title' => $document->title, 'label' => $partial ? 'Beginning' : 'Full text', 'excerpt' => Str::limit($text, self::EXCERPT)];
        } else {
            $search = $this->index->search(collect([$document]), $question, (int) config('legalworkspace.ai.document_passages', 8), [
                'user_id' => $context->user->id, 'case_id' => $document->case_id, 'document_id' => $document->id, 'conversation_id' => $conversation->id,
            ]);
            $mode = $search['mode'];
            $passages = [];
            $used = 0;
            $partial = true;
            foreach ($search['passages'] as $passage) {
                $chunk = $passage['chunk']->content;
                if ($used + mb_strlen($chunk) > $budget) {
                    break;
                }
                $used += mb_strlen($chunk);
                $label = 'Passage '.(count($passages) + 1);
                $passages[] = "[{$label}]\n{$chunk}";
                $sources[] = ['type' => 'document', 'uuid' => $document->uuid, 'title' => $document->title, 'label' => $label, 'excerpt' => Str::limit($chunk, self::EXCERPT)];
            }
            if ($passages === []) {
                // Nothing matched: read the beginning instead.
                $partial = mb_strlen($text) > $budget;
                $passages[] = mb_substr($text, 0, $budget);
                $sources[] = ['type' => 'document', 'uuid' => $document->uuid, 'title' => $document->title, 'label' => $partial ? 'Beginning' : 'Full text', 'excerpt' => Str::limit($text, self::EXCERPT)];
            } elseif (mb_strlen($text) <= $budget) {
                $partial = false;
            }
            $body = "RELEVANT PASSAGES OF THE DOCUMENT:\n".implode("\n\n", $passages);
        }

        $parts = [$header, $body];
        foreach (array_values($this->library->sectionsMentionedIn($question)) as $i => ['act' => $act, 'section' => $section]) {
            [$part, $source] = $this->librarySection($act, $section, $i + 1);
            $parts[] = "LEGAL REFERENCE LIBRARY:\n".$part;
            $sources[] = $source;
        }

        return new AiGrounding(
            $this->compose($parts),
            $sources,
            $partial,
            $mode,
            fn () => [['uuid' => $document->uuid, 'title' => $document->title, 'text' => $text]],
        );
    }

    /** @return Collection<int, Document> active documents of the case the user may open */
    public function caseDocuments(PracticeContext $context, LegalCase $case): Collection
    {
        return $this->documents->documents($context)
            ->where('documents.case_id', $case->id)
            ->whereNull('documents.archived_at')
            ->whereNotNull('documents.current_version_id')
            ->orderBy('documents.id')
            ->limit(200)
            ->get();
    }

    private function caseRecord(LegalCase $case): string
    {
        $fields = [
            'Title' => $case->title,
            'Case number' => $case->case_number,
            'CNR' => $case->cnr_number,
            'Category' => $case->category?->value,
            'Case type' => $case->case_type,
            'Court' => trim(($case->court_name ?? '').($case->court_location ? ', '.$case->court_location : ''), ', '),
            'Judge' => $case->judge_name,
            'Petitioner / plaintiff' => $case->petitioner,
            'Respondent / defendant' => $case->respondent,
            'Opposing advocate' => $case->opposing_advocate,
            'Our client is the' => $case->client_side?->value,
            'Status' => $case->status?->value,
            'Filed on' => $case->filed_on?->toDateString(),
            'Filing year' => $case->filing_year,
            'Next hearing' => $case->next_hearing_date?->toDateString(),
            'Description' => $case->description ? Str::limit($case->description, 1500) : null,
        ];

        return collect($fields)->filter(fn ($v) => $v !== null && $v !== '')->map(fn ($v, $k) => "{$k}: {$v}")->implode("\n");
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function librarySection(LegalSource $act, LegalSourceSection $section, int $n): array
    {
        $label = 'Section '.$section->number;
        $text = Str::limit($section->text, 6000);

        return [
            "[Library {$n}] {$act->title} — {$label}".($section->heading ? " ({$section->heading})" : '')."\nSource: {$act->source_url}\n{$text}",
            ['type' => 'library', 'uuid' => $act->uuid, 'title' => $act->title, 'label' => $label, 'excerpt' => Str::limit($section->text, self::EXCERPT), 'url' => $act->source_url],
        ];
    }

    /**
     * @param  Collection<int, Document>  $documents
     * @return list<array{uuid: string, title: string, text: string}>
     */
    private function documentTexts(Collection $documents): array
    {
        $texts = [];
        foreach ($documents as $document) {
            $text = $this->index->text($document);
            if ($text !== null) {
                $texts[] = ['uuid' => $document->uuid, 'title' => $document->title, 'text' => mb_substr($text, 0, 300_000)];
            }
        }

        return $texts;
    }

    /** @param  array<int, string|null>  $parts */
    private function compose(array $parts): string
    {
        return implode("\n\n", array_filter($parts, fn ($p) => $p !== null && $p !== ''));
    }

    private function budget(): int
    {
        return max(2000, (int) config('legalworkspace.ai.context_characters', 12000));
    }

    private function requireContext(?PracticeContext $context): PracticeContext
    {
        if ($context === null) {
            abort(404);
        }

        return $context;
    }
}
