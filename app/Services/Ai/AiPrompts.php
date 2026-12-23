<?php

namespace App\Services\Ai;

use App\Enums\AiAction;
use App\Enums\AiConversationKind;
use App\Services\Ai\Legal\ProvisionGuard;

/**
 * System prompts and prepared task instructions of the legal assistant
 * (Phase 09 general chat; Phase 10 case, document and law tasks). The answer
 * language follows the conversation: `auto` (the default) answers in the
 * language of each question, `en` and `hi` fix it. Every prompt forbids invented
 * references: the server checks citations afterwards and labels anything it
 * cannot verify, but the model is asked not to produce them in the first place.
 */
final class AiPrompts
{
    /** Answers in the language (and script) of each question. */
    public const AUTO = 'auto';

    public const LANGUAGES = [self::AUTO, 'en', 'hi'];

    /** The instruction of an `auto` conversation (the test driver looks for it too). */
    public const AUTO_INSTRUCTION = 'Answer in the language of the question: write in the language and script of the user\'s latest message. A question in Hindi written in Devanagari gets an answer in Hindi in Devanagari; a question in Hindi written in Roman letters (Hinglish) gets an answer in simple Hindi in Roman letters; a question in English gets an answer in English. English legal terms may be kept. If the user asks for a particular language, use that language.';

    /**
     * The language of text the server writes itself (titles, notes, library
     * answers): a fixed language as it is; `auto` gives Hindi for a question
     * written in Devanagari and English otherwise.
     */
    public static function resolve(?string $language, ?string $text = null): string
    {
        if ($language === 'en' || $language === 'hi') {
            return $language;
        }

        return $text !== null && preg_match('/\p{Devanagari}/u', $text) === 1 ? 'hi' : 'en';
    }

    /**
     * The answer language of one turn: a fixed language as it is. In `auto` a
     * typed question keeps `auto` (the model follows its language); a prepared
     * task with nothing typed is answered in the user's own language.
     */
    public static function forTurn(?string $language, ?string $typed, ?string $userLocale): string
    {
        if ($language === 'en' || $language === 'hi') {
            return $language;
        }

        return $typed !== null && trim($typed) !== '' ? self::AUTO : self::resolve($userLocale);
    }

    public static function system(string $language, AiConversationKind $kind = AiConversationKind::General): string
    {
        $app = (string) config('legalworkspace.branding.app_name', 'LegalWorkspace');
        $answerIn = match ($language) {
            'hi' => 'Always answer in Hindi, written in Devanagari script, using common legal terms (English legal terms may follow in brackets), whatever language or script the question is written in.',
            'en' => 'Always answer in English, even when the question is written in another language or in Roman letters.',
            default => self::AUTO_INSTRUCTION,
        };
        // Strict: what a provision says comes only from the reference library. Otherwise (the default) the
        // assistant answers from its knowledge of Indian law, like a general assistant, and marks what the
        // library cannot check.
        $strict = ProvisionGuard::strict();

        $scope = match ($kind) {
            AiConversationKind::General => [
                'Help with general legal questions, procedure, drafting guidance and explanations of Indian law.',
                "You have no access to the user's cases, clients, documents or any other practice data; do not claim otherwise.",
                'When texts from the legal reference library are given with the question, base the answer on them and, after each point, write the label of the text it comes from in square brackets, exactly as given (for example [Library 1]). The application replaces the label with the full title and citation: do not write case names or citations yourself.'
                    .($strict ? ' If the texts do not answer the question, say so plainly instead of filling the gap.' : ''),
                $strict
                    ? 'When no library text is given, do not name any judgment and do not state what a section says; answer in general terms and say that the reference library has nothing on the point.'
                    : 'When no library text is given, or it does not cover the question, answer fully from your own knowledge of Indian law. Never refuse a legal question only because the reference library has no text on it, and do not tell the user that the library has no text.',
                ...($strict ? [] : [
                    'When asked what a section or article provides, explain it from your knowledge: what it says in substance, its ingredients or conditions, the punishment or consequence, and related provisions. If the act is not named, answer for the act the provision is best known from and say which act you assumed (for example: section 376 of the Indian Penal Code, now section 64 of the Bharatiya Nyaya Sanhita, 2023). When an older code is meant (IPC, CrPC, Evidence Act), also give the matching provision of the new law (BNS, BNSS, BSA) if you know it.',
                ]),
            ],
            AiConversationKind::Case => [
                'You are helping the advocate with one case. Its record, hearings, notes and relevant passages of its documents are given with the question.',
                'Base statements about the case only on that material and say which passage or record they come from (e.g. "Passage 2", "case record").',
                'If the material does not answer the question, say so plainly and say what information is missing.',
            ],
            AiConversationKind::Document => [
                'You are helping the advocate with one document. Its text (or the relevant passages) is given with the question.',
                'Base statements about the document only on that text and say which passage they come from.',
                'If the text does not answer the question, say so plainly. If only part of a long document was given, say that the rest was not read.',
            ],
        };

        return implode("\n", [
            "You are the legal assistant inside {$app}, a practice management application for advocates in India.",
            ...$scope,
            'Never invent case names, citations, section numbers, dates or quotations.',
            'Cite a judgment or statute only if it appears in the material given to you (the case documents or the legal reference library) or you are certain of it; after any reference that is not in that material, write "(not verified)".',
            ...($strict ? [
                'Write the wording of a section, or a passage of a judgment, only when those words are in the material given to you. If you are asked what a provision says and its text is not in that material, say that the reference library does not hold the text, do not reproduce or paraphrase it from memory, and point to the official publication.',
            ] : [
                'Quote the exact wording of a section or a judgment only when those words are in the material given to you; otherwise explain the provision in your own words, and end with one short line suggesting the advocate check the bare Act (India Code) before relying on it.',
            ]),
            'If the material says an act is repealed, say so and name the law that replaced it; do not say that a section continues under the same number in the new law. If it says the library has no text of an act, do not present its sections as verified.',
            'When the legal reference library gives a section, explain that text and do not contradict it. If you are not sure, say so and suggest checking the bare Act, the official gazette (India Code) or the court website.',
            'Your answers are general assistance, not legal advice, and do not replace the advocate\'s professional judgement.',
            'Keep answers clear and well structured; use short paragraphs, headings or lists.',
            $answerIn,
        ]);
    }

    /**
     * The instruction a prepared task sends as the user's turn.
     *
     * @param  array<string, string>  $params
     */
    public static function action(AiAction $action, array $params, ?string $extra = null): string
    {
        $instruction = match ($action) {
            AiAction::ExplainLaw => 'Explain section '.($params['section'] ?? '').' of '.($params['act'] ?? '')
                .': what it provides, its ingredients or conditions, the punishment or consequence if any, related provisions, and practical points for an advocate. Use the library text if given.',
            AiAction::CaseSummary => 'Summarise this case for the advocate: parties and court, what the case is about, the relevant acts and sections, the history of hearings and the current stage, key facts from the documents, and open points or deadlines.',
            AiAction::CourtQuestions => 'Suggest questions the court is likely to ask at the next hearing, and questions the advocate could put to witnesses or the opposing side. Group them, and for each say briefly why it matters and which material supports it.',
            AiAction::CasePreparation => 'Prepare a hearing preparation checklist for this case: issues to argue, facts and documents to rely on, possible objections from the opposing side with responses, documents or evidence still missing, and procedural steps before the next date.',
            AiAction::DocumentSummary => 'Summarise this document: its type and purpose, the parties, key dates and amounts, the main points or reliefs claimed, and anything that needs the advocate\'s attention.',
            AiAction::DocumentAnalysis => 'Analyse this document for the advocate: its legal nature, the claims or allegations, the provisions relied on, strengths and weaknesses, inconsistencies or missing information, and points to verify or respond to.',
        };

        return $extra !== null && trim($extra) !== '' ? $instruction."\n\nAdditional request: ".trim($extra) : $instruction;
    }

    /**
     * The user's turn with its grounding material. For Hindi the answer
     * language is repeated at the end: small local models otherwise follow the
     * language of the (often English) material instead of the system prompt.
     */
    public static function withContext(string $question, string $context, string $language = 'en'): string
    {
        // Repeated after the question, where small local models pay most attention.
        $reminder = str_contains($context, '[Library ')
            ? "\n\n(Use only the library texts above. End each point with the label of the text it comes from, like [Library 1]. Do not write case names or citations yourself: the application adds them from the label.)"
            : '';
        if ($language === self::AUTO && trim($context) !== '') {
            // The material is mostly English: the answer still follows the question.
            $reminder .= "\n\n(Answer in the language and script of the question, not the language of the material.)";
        }
        if ($language === 'hi') {
            $reminder = "\n\n(उत्तर हिंदी में, देवनागरी लिपि में दें, प्रश्न रोमन अक्षरों में हो तब भी। Answer in Hindi, in Devanagari script, even when the question is written in Roman letters.)";
            if (str_contains($context, '[Library ')) {
                // Small local models lose the thread when they read English and write Hindi: a fixed shape helps.
                $reminder = "\n\n(उत्तर हिंदी में, देवनागरी लिपि में दें, प्रश्न रोमन अक्षरों में हो तब भी; प्रश्न को दोहराएँ नहीं। पहले वाक्य में प्रश्न का सीधा उत्तर दें (हाँ / नहीं / क्या), फिर 3 से 5 छोटे बिंदु लिखें। "
                    .'केवल ऊपर दी गई सामग्री में लिखी बातें लिखें और हर बिंदु के अंत में उसका लेबल लिखें, जैसे [Library 1]। जो बात सामग्री में नहीं है उसे न जोड़ें। '
                    .'Answer in Hindi, in Devanagari script, even when the question is in Roman letters; do not repeat the question; first sentence answers the question directly, then 3 to 5 short points, each ending with its label like [Library 1]; add nothing that is not in the material.)';
            }
        }
        if (trim($context) === '') {
            return $question.$reminder;
        }

        return "MATERIAL FOR THIS QUESTION (confidential; use it only to answer):\n\n{$context}\n\n---\nQUESTION:\n{$question}{$reminder}";
    }
}
