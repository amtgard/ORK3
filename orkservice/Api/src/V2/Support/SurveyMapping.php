<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * Surveys family (R-17): maps domain survey rows, pages, questions, options and images to the v2 schemas
 * (`Survey`, `SurveySummary`, `SurveyPage`, `SurveyQuestion`, `SurveyQuestionSettings`, `SurveyOption`,
 * `SurveyImage`, `SurveyPairwisePlan`). Pure except for the image and Markdown helpers of the `\Survey` object the
 * caller passes in (Survey::imagePayload checks the phone rendition on disk; Survey::renderMarkdown renders with the
 * survey image allow-list). Never maps an edit-link column.
 */
final class SurveyMapping
{
    /** Settings keys per question type, as the schema names them (rating's min/max and number's/date's are split). */
    private const SETTINGS_NULL = [
        'randomize' => null, 'min_select' => null, 'max_select' => null, 'scale_min' => null, 'scale_max' => null,
        'min_label' => null, 'max_label' => null, 'icon' => null, 'require_all_rows' => null, 'rank_all' => null,
        'max_length' => null, 'placeholder' => null, 'number_min' => null, 'number_max' => null, 'step' => null,
        'unit' => null, 'date_min' => null, 'date_max' => null, 'caption' => null,
    ];

    /** ork_survey.scope_id is 0 for an Amtgard-wide survey. */
    public static function scopeId(array $row): ?int
    {
        return (string) ($row['scope_type'] ?? '') === 'ork' ? null : Values::id($row['scope_id'] ?? null);
    }

    /** A survey list row (Survey::listManageable / listForScope, decorated) for `SurveySummary`. */
    public static function summary(array $r, string $access, bool $canViewResults, ?string $resultsOpensAt): array
    {
        $count = $r['ResponseCount'] ?? null;
        return [
            'survey_id' => (int) $r['survey_id'],
            'title' => (string) $r['title'],
            'slug' => (string) $r['slug'],
            'scope_type' => (string) $r['scope_type'],
            'scope_id' => self::scopeId($r),
            'scope_name' => (string) ($r['ScopeName'] ?? ''),
            'status' => (string) $r['status'],
            'open_at' => Values::dateTime($r['open_at'] ?? null),
            'close_at' => Values::dateTime($r['close_at'] ?? null),
            'opens_scheduled' => !empty($r['OpensScheduled']),
            'closed_scheduled' => !empty($r['ClosedScheduled']),
            'locked' => !empty($r['Locked']),
            'access' => $access,
            'response_count' => $count === null ? null : (int) $count,
            'can_view_results' => $canViewResults,
            'results_opens_at' => Values::dateTime($resultsOpensAt),
            'creator_player_id' => Values::id($r['CreatorId'] ?? null),
            'creator_persona' => Values::text($r['CreatorPersona'] ?? null),
            'created_at' => Values::dateTime($r['created_at'] ?? null),
            'updated_at' => Values::dateTime($r['updated_at'] ?? null),
        ];
    }

    /**
     * The builder view (Survey::get payload) for `Survey`.
     *
     * @param array{Survey:array,Pages:list<array>,Questions:list<array>,Images:list<array>,Locked:bool,EditAvailable?:bool} $d
     */
    public static function detail(array $d, string $scopeName, \Survey $survey): array
    {
        $s = $d['Survey'];
        $images = [];
        foreach ($d['Images'] ?? [] as $img) {
            $images[(int) $img['image_id']] = self::image($img, $survey);
        }
        $pages = self::pages($d['Pages'] ?? [], $d['Questions'] ?? [], $images, $survey);
        $audience = json_decode((string) ($s['audience_kingdom_ids'] ?? ''), true);

        return [
            'survey_id' => (int) $s['survey_id'],
            'title' => (string) $s['title'],
            'slug' => (string) $s['slug'],
            'scope_type' => (string) $s['scope_type'],
            'scope_id' => self::scopeId($s),
            'scope_name' => $scopeName,
            'status' => (string) $s['status'],
            'description' => Values::text($s['description'] ?? null),
            'welcome_md' => Values::text($s['welcome_md'] ?? null),
            'welcome_html' => $survey->renderMarkdown($s['welcome_md'] ?? null),
            'welcome_image_id' => Values::id($s['welcome_image_id'] ?? null),
            'thanks_md' => Values::text($s['thanks_md'] ?? null),
            'thanks_html' => $survey->renderMarkdown($s['thanks_md'] ?? null),
            'thanks_image_id' => Values::id($s['thanks_image_id'] ?? null),
            'open_at' => Values::dateTime($s['open_at'] ?? null),
            'close_at' => Values::dateTime($s['close_at'] ?? null),
            'audience_kingdom_ids' => is_array($audience) ? array_values(array_filter(array_map(Values::id(...), $audience))) : [],
            'audience_active_only' => !empty($s['audience_active_only']),
            'audience_min_tenure_months' => (int) ($s['audience_min_tenure_months'] ?? 0),
            'audience_recent_months' => (int) ($s['audience_recent_months'] ?? 0),
            'audience_occurrence_id' => Values::id($s['audience_event_calendardetail_id'] ?? null),
            'data_gate_enabled' => !empty($s['data_gate_enabled']),
            'results_share' => (string) ($s['results_share'] ?? 'none'),
            'results_share_timing' => (string) ($s['results_share_timing'] ?? 'after_close'),
            'bonus_credit_category_id' => Values::id($s['bonus_category_id'] ?? null),
            'show_banner' => !empty($s['show_banner']),
            'show_progress' => !empty($s['show_progress']),
            'allow_resume' => !empty($s['allow_resume']),
            'allow_edit' => !empty($s['allow_edit']),
            'edit_available' => !empty($d['EditAvailable']),
            'accent_color' => Values::text($s['accent_color'] ?? null),
            'response_count' => (int) ($s['response_count'] ?? 0),
            'locked' => !empty($d['Locked']),
            'creator_player_id' => Values::id($s['CreatorId'] ?? null),
            'creator_persona' => Values::text($s['CreatorPersona'] ?? null),
            'created_at' => Values::dateTime($s['created_at'] ?? null),
            'updated_at' => Values::dateTime($s['updated_at'] ?? null),
            'opened_at' => Values::dateTime($s['opened_at'] ?? null),
            'closed_at' => Values::dateTime($s['closed_at'] ?? null),
            'pages' => $pages,
            'images' => array_values($images),
        ];
    }

    /**
     * A survey's images (image_id => `SurveyImage`) and its flat question rows, each with its options under `options`,
     * composed from the pure readers (extracted verbatim from the respondent runner, P3-14, so the writes read back
     * exactly what the definition GET and the runner emit).
     *
     * @return array{images: array<int,array>, questions: list<array>}
     */
    public static function load(\ApiDataSurveys $data, \Survey $survey, int $surveyId): array
    {
        $images = [];
        foreach ($data->survey_images($surveyId) as $img) {
            $images[(int) $img['image_id']] = self::image($img, $survey);
        }
        $options = [];
        foreach ($data->survey_options($surveyId) as $o) {
            $options[(int) $o['question_id']][] = $o;
        }
        $questions = [];
        foreach ($data->survey_questions($surveyId) as $q) {
            $q['options'] = $options[(int) $q['question_id']] ?? [];
            $questions[] = $q;
        }
        return ['images' => $images, 'questions' => $questions];
    }

    /**
     * Pages with their questions nested, in survey order. $questions are flat rows (each with `page_id`, decoded or
     * raw `settings`, and its options under `Options` or `options`); $images is image_id => `SurveyImage`.
     *
     * @param list<array> $pages
     * @param list<array> $questions
     * @param array<int,array> $images
     * @param (callable(array):list<array>)|null $orderOptions reorders one question's mapped options (the respondent shuffle)
     */
    public static function pages(array $pages, array $questions, array $images, \Survey $survey, ?callable $orderOptions = null): array
    {
        $byPage = [];
        foreach ($questions as $q) {
            $byPage[(int) $q['page_id']][] = self::question($q, $images, $survey, $orderOptions);
        }
        $out = [];
        foreach ($pages as $p) {
            $pid = (int) $p['page_id'];
            $out[] = [
                'survey_page_id' => $pid,
                'title' => Values::text($p['title'] ?? null),
                'description_md' => Values::text($p['description_md'] ?? null),
                'description_html' => $survey->renderMarkdown($p['description_md'] ?? null),
                'show_if_question_id' => Values::id($p['show_if_question_id'] ?? null),
                'show_if_option_id' => Values::id($p['show_if_option_id'] ?? null),
                'questions' => $byPage[$pid] ?? [],
            ];
        }
        return $out;
    }

    /** @param array<int,array> $images */
    public static function question(array $q, array $images, \Survey $survey, ?callable $orderOptions = null): array
    {
        $type = (string) $q['type'];
        $options = array_map(self::option(...), $q['Options'] ?? $q['options'] ?? []);
        if ($orderOptions !== null) {
            $options = $orderOptions($q, $options);
        }
        $choices = 0;
        foreach ($options as $o) {
            $choices += $o['role'] === 'choice' ? 1 : 0;
        }
        $imageId = Values::id($q['image_id'] ?? null);
        return [
            'survey_question_id' => (int) $q['question_id'],
            'type' => $type,
            'prompt' => (string) $q['prompt'],
            'help_md' => Values::text($q['help_md'] ?? null),
            'help_html' => $survey->renderMarkdown($q['help_md'] ?? null),
            'image' => $imageId !== null ? ($images[$imageId] ?? null) : null,
            'required' => !empty($q['required']),
            'settings' => self::settings($type, $q['settings'] ?? null),
            'show_if_question_id' => Values::id($q['show_if_question_id'] ?? null),
            'show_if_option_id' => Values::id($q['show_if_option_id'] ?? null),
            'options' => $options,
            'pairwise' => $type === 'pairwise' ? \SurveyTypes::pairwisePlan($choices) : null,
        ];
    }

    public static function option(array $o): array
    {
        $num = $o['value_num'] ?? null;
        return [
            'option_id' => (int) $o['option_id'],
            'role' => (string) ($o['role'] ?? 'choice'),
            'label' => (string) $o['label'],
            'value_num' => $num === null || $num === '' ? null : (float) $num,
            'is_other' => !empty($o['is_other']),
            'is_exclusive' => !empty($o['is_exclusive']),
        ];
    }

    /** ork_survey_image row (image_id, ext, token, width, height) for `SurveyImage`. */
    public static function image(array $img, \Survey $survey): array
    {
        return ['survey_image_id' => (int) $img['image_id']] + $survey->imagePayload($img);
    }

    /**
     * Stored settings (JSON text or decoded) normalised through SurveyTypes::validateSettings, flattened onto the
     * schema's keys. A stored set the validator refuses falls back to the type's defaults.
     */
    public static function settings(string $type, mixed $raw): array
    {
        $v = \SurveyTypes::validateSettings($type, is_array($raw) || is_string($raw) ? $raw : null);
        $s = $v['ok'] ? $v['settings'] : \SurveyTypes::defaultSettings($type);
        $out = self::SETTINGS_NULL;
        foreach ($s as $k => $val) {
            switch ($k) {
                case 'min':
                case 'max':
                    $key = match ($type) {
                        'rating' => $k === 'min' ? 'scale_min' : 'scale_max',
                        'number' => $k === 'min' ? 'number_min' : 'number_max',
                        default => $k === 'min' ? 'date_min' : 'date_max',
                    };
                    $out[$key] = $val;
                    break;
                default:
                    if (array_key_exists($k, $out)) {
                        $out[$k] = $val;
                    }
            }
        }
        return $out;
    }
}
