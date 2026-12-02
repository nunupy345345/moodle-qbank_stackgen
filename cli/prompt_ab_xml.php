<?php
// This file is part of Moodle - http://moodle.org/

/**
 * KC版のXML生成プロンプトの規則（xml）の効果を、Stage 4 の生成だけを繰り返して比べる実験用CLI。
 *
 * ジョブは作らず、CAS検証・登録・リトライもしない。DBは読むだけで、書かない。確定済みの入力（OCR結果・教員確定の誤答例・RAG結果）を
 * ジョブから読み、規則なし(A)と規則あり(B)で同じ問題を同じ回数生成して、出力のXMLの構造だけを見る。
 * 指標: 整形式でない／<input> の <options> に子要素がある／登録と同じパース(qformat_xml)に失敗する、の割合。
 * 結果は --out の JSON Lines に追記する（1行=1回の生成）。
 *
 * 実行例（8並列）:
 *   php prompt_ab_xml.php --from=123 --to=140 --reps=4 --shard=0 --of=8 --arms=A,C --retry --out=/tmp/ab_0.jsonl
 *
 * @package    qbank_stackgen
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

list($options, $unrecognized) = cli_get_params(
    ['from' => 0, 'to' => 0, 'reps' => 1, 'shard' => 0, 'of' => 1, 'out' => '', 'arms' => 'A,C', 'limit' => 0, 'retry' => false, 'help' => false],
    ['h' => 'help']
);
if ($unrecognized || !empty($options['help']) || $options['out'] === '' || empty($options['from'])) {
    echo "Usage: php prompt_ab_xml.php --from=123 --to=140 --reps=4 [--shard=0 --of=8] [--limit=N] --out=/tmp/ab.jsonl\n";
    exit(1);
}

$apikey = get_config('qbank_stackgen', 'google_api_key');
$generator = new \qbank_stackgen\api\llm_generator();

// 作業リスト: (問題, 規則, 反復) の組。反復を内側にして、同じ問題の A と B が近い時刻になるようにする。
$work = [];
$jobs = $DB->get_records_select('qbank_stackgen_jobs', 'id >= :f AND id <= :t', ['f' => (int)$options['from'], 't' => (int)$options['to']], 'id');
foreach ($jobs as $job) {
    if (empty($job->ocr_result) || empty($job->kc_feedback_confirmed)) {
        continue;
    }
    $ocr = json_decode($job->ocr_result, true);
    $problems = $ocr['problems'] ?? [$ocr];
    $fbp = (json_decode($job->kc_feedback_confirmed, true)['problems'] ?? []);
    $rag = json_decode($job->rag_examples_used ?? '', true) ?: [];
    foreach ($problems as $i => $problem) {
        $qt = trim((string)($fbp[$i]['questiontext'] ?? ''));
        if ($qt !== '') {
            $problem['question_text'] = $qt;
            $problem['stack_question_text'] = $qt;
        }
        for ($rep = 1; $rep <= (int)$options['reps']; $rep++) {
            foreach (explode(',', $options['arms']) as $arm) {
                $work[] = ['job' => (int)$job->id, 'q' => $i, 'rep' => $rep, 'arm' => trim($arm), 'course' => (int)$job->courseid,
                    'problem' => $problem, 'wa' => $fbp[$i]['wronganswers'] ?? [], 'name' => $fbp[$i]['name'] ?? '',
                    'rag' => $rag[$i] ?? []];
            }
        }
    }
}
if (!empty($options['limit'])) {
    $work = array_slice($work, 0, (int)$options['limit']);
}

$shard = (int)$options['shard'];
$of = max(1, (int)$options['of']);
$done = 0;
foreach ($work as $idx => $w) {
    if ($idx % $of !== $shard) {
        continue;
    }
    $row = ['job' => $w['job'], 'q' => $w['q'], 'rep' => $w['rep'], 'arm' => $w['arm']];
    try {
        // A=規則なし、B=規則 xml（<options>の注意のみだった旧版の記録。現在の xml は <text> の閉じ忘れの注意も含む）、C=現在の xml。
        $rules = in_array($w['arm'], ['B', 'C'], true) ? 'xml' : '';
        [$xml, $cot] = $generator->generate_one($apikey, $w['problem'], $w['q'] + 1, $w['wa'], $w['name'], '', $w['rag'], 'all_nodes', $rules);
        $dom = new \DOMDocument();
        $wellformed = @$dom->loadXML($xml);
        $nested = false;
        if ($wellformed) {
            foreach ($dom->getElementsByTagName('input') as $input) {
                foreach ($input->getElementsByTagName('options') as $opt) {
                    foreach ($opt->childNodes as $c) {
                        if ($c->nodeType === XML_ELEMENT_NODE) {
                            $nested = true;
                        }
                    }
                }
            }
        }
        $row += ['ok' => true, 'wellformed' => (bool)$wellformed, 'nested_options' => $nested,
            'parse_error' => $wellformed ? \qbank_stackgen\question_importer::parse_check($xml, $w['course']) : 'malformed', 'len' => strlen($xml)];
        // --retry: 整形式でない出力に、エラー文だけを変えて1回ずつ再生成させ、直るかを見る（plain=従来の文、detail=誤りの位置つき）。
        if (!$wellformed && !empty($options['retry'])) {
            foreach (['plain' => false, 'detail' => true] as $label => $detail) {
                try {
                    $msg = \qbank_stackgen\api\maxima_validator::xml_parse_message($xml, $w['q'] + 1, $detail);
                    [$xml2, ] = $generator->generate_one($apikey, $w['problem'], $w['q'] + 1, $w['wa'], $w['name'], $msg, $w['rag'], 'all_nodes', $rules);
                    $d2 = new \DOMDocument();
                    $row["retry_{$label}_fixed"] = (bool)@$d2->loadXML($xml2);
                } catch (\Throwable $e2) {
                    $row["retry_{$label}_fixed"] = null;
                }
            }
        }
    } catch (\Throwable $e) {
        $row += ['ok' => false, 'error' => \core_text::substr($e->getMessage(), 0, 200)];
    }
    file_put_contents($options['out'], json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    $done++;
}
echo "shard {$shard}/{$of}: {$done} 回\n";
