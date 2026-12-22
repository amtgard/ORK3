<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The dues endpoints: what reaches the library for each route, and what never does. */
final class DuesPaymentAjaxTest extends TestCase
{
    private const WRITES = [
        ['player', '501/record'], ['player', '501/revoke'],
        ['handle', 'park/77/record'], ['handle', 'park/77/book'], ['handle', 'park/77/settle'],
        ['handle', 'park/77/keep'], ['handle', 'park/77/revoke'], ['handle', 'park/77/voidentry'],
        ['handle', 'park/77/restoreentry'], ['handle', 'kingdom/7/confirmreceipt'],
        ['handle', 'kingdom/7/saveshare'],
    ];

    public function testReadsPassTheRouteToTheLibrary(): void
    {
        foreach ([
            ['player', '501/context', [], 'GetPlayerContext', ['tok', 501]],
            ['player', '501/payment', ['dues_id' => '9'], 'GetPayment', ['tok', 9]],
            ['handle', 'park/77/context', [], 'GetLedgerContext', ['tok', 'park', 77]],
            ['handle', 'park/77/attention', [], 'GetAttention', ['tok', 'park', 77]],
            ['handle', 'park/77/owed', [], 'GetParkOwed', ['tok', 77]],
            ['handle', 'kingdom/7/owed', [], 'GetKingdomOwed', ['tok', 7]],
            ['handle', 'kingdom/7/share', [], 'GetShareSettings', ['tok', 7]],
        ] as [$action, $route, $get, $method, $args]) {
            [, $calls] = $this->request($action, $route, ['http' => 'GET', 'get' => $get]);
            $this->assertSame([[$method, $args]], $calls, $route);
        }
    }

    public function testWritesNeedPost(): void
    {
        foreach (self::WRITES as [$action, $route]) {
            [$out, $calls] = $this->request($action, $route, ['http' => 'GET']);
            $this->assertSame(['status' => 4, 'error' => 'Use POST'], $out, $route);
            $this->assertSame([], $calls, $route);
        }
    }

    public function testLoginAndIdsAreChecked(): void
    {
        [$out, $calls] = $this->request('handle', 'park/77/record', ['session' => []]);
        $this->assertSame(5, $out['status']);
        $this->assertSame([], $calls);
        foreach ([['handle', 'park/x/context'], ['player', '/context'], ['handle', 'park/77/nothing'],
            ['player', '501/nothing'], ['handle', 'park/77/confirmreceipt'],
            ['handle', 'parks/77/attention'], ['handle', '/77/keep'],
            ['handle', 'park/77/share'], ['handle', 'park/77/saveshare']] as [$action, $route]) {
            [$out, $calls] = $this->request($action, $route);
            $this->assertSame(4, $out['status'], $route);
            $this->assertSame([], $calls, $route);
        }
    }

    public function testAProfileRecordIsOneRowForThePlayerInTheRoute(): void
    {
        [, $calls] = $this->request('player', '501/record', ['post' => [
            'mundane_id' => '999', 'ledger_type' => 'park', 'ledger_id' => '77', 'request_key' => 'abcdefgh',
            'confirm' => 'c1', 'dues_from' => '2026-03-01', 'months' => '6', 'dues_for_life' => 'false',
            'payment' => 'received', 'amount' => '6', 'paid_on' => '2026-03-01', 'method' => 'cash',
            'reference_no' => ['x'], 'link_entry_id' => '4', 'extra' => 'no',
        ]]);
        $this->assertSame([['RecordDues', ['tok', [
            'LedgerType' => 'park', 'LedgerId' => '77', 'RequestKey' => 'abcdefgh', 'Confirm' => 'c1',
            'Rows' => [[
                'MundaneId' => 501, 'DuesFrom' => '2026-03-01', 'Months' => '6', 'DuesForLife' => 0,
                'Payment' => 'received', 'Amount' => '6', 'PaidOn' => '2026-03-01', 'Method' => 'cash',
                'LinkEntryId' => '4',
            ]],
        ]]]], $calls);
    }

    public function testADialogRecordTakesItsRowsFromJson(): void
    {
        [, $calls] = $this->request('handle', 'park/77/record', ['post' => [
            'request_key' => 'abcdefgh', 'ledger_type' => 'kingdom', 'ledger_id' => '7',
            'rows' => json_encode([
                ['mundane_id' => 501, 'dues_for_life' => true, 'amount' => ['x'], 'Extra' => 1],
                ['mundane_id' => 502, 'dues_for_life' => '0', 'paid_on' => null],
            ]),
        ]]);
        // The ledger is the route's, whatever the form says.
        $this->assertSame([['RecordDues', ['tok', [
            'LedgerType' => 'park', 'LedgerId' => 77, 'RequestKey' => 'abcdefgh', 'Confirm' => '',
            'Rows' => [['MundaneId' => 501, 'DuesForLife' => 1], ['MundaneId' => 502, 'DuesForLife' => 0]],
        ]]]], $calls);
    }

    public function testRowsMustBeAShortListOfRows(): void
    {
        $many = json_encode(array_fill(0, 51, ['mundane_id' => 1]));
        foreach (['', 'nonsense', '5', '{"a":{}}', '[1,2]', $many, ['x']] as $rows) {
            [$out, $calls] = $this->request('handle', 'park/77/record', ['post' => ['rows' => $rows]]);
            $this->assertSame(4, $out['status'], json_encode($rows));
            $this->assertSame([], $calls);
        }
    }

    public function testTheOtherWritesMapTheirFields(): void
    {
        foreach ([
            ['park/77/book', ['dues_id' => '9', 'amount' => '6', 'paid_on' => '2026-03-01', 'method' => 'cash',
                'reference_no' => 'r', 'link_entry_id' => '', 'confirm' => 'c1'], 'BookDues', ['tok', 'park', 77, [
                    'DuesId' => '9', 'LinkEntryId' => '', 'Amount' => '6', 'PaidOn' => '2026-03-01',
                    'Method' => 'cash', 'ReferenceNo' => 'r', 'Confirm' => 'c1']]],
            ['park/77/settle', ['dues_ids' => '9,10,', 'reason' => 'free'],
                'SettleWithoutEntry', ['tok', 'park', 77, ['9', '10'], 'free']],
            ['park/77/keep', ['dues_id' => '9'], 'KeepAsIs', ['tok', 'park', 77, 9]],
            ['park/77/revoke', ['dues_id' => '9', 'money' => 'refund', 'refund_date' => '2026-03-02',
                'refund_method' => 'cash'], 'RevokeDues', ['tok', [
                    'DuesId' => '9', 'Money' => 'refund', 'RefundDate' => '2026-03-02', 'RefundMethod' => 'cash']]],
            ['park/77/restoreentry', ['id' => '4'], 'RestoreEntry', ['tok', 'park', 77, 4]],
            ['kingdom/7/confirmreceipt', ['entry_id' => '4', 'amount' => '8', 'received_on' => '2026-03-02',
                'method' => 'check', 'reference_no' => ''], 'ConfirmReceipt', ['tok', 7, [
                    'EntryId' => '4', 'Amount' => '8', 'ReceivedOn' => '2026-03-02', 'Method' => 'check',
                    'ReferenceNo' => '']]],
        ] as [$route, $post, $method, $args]) {
            [, $calls] = $this->request('handle', $route, ['post' => $post]);
            $this->assertSame([[$method, $args]], $calls, $route);
        }
    }

    public function testShareSettingsAreSentAsTheyWereTyped(): void
    {
        [, $calls] = $this->request('handle', 'kingdom/7/saveshare', ['post' => [
            'enabled' => '1', 'percent' => '25', 'levels' => '{"1":"0","2":""}', 'extra' => 'no',
        ]]);
        $this->assertSame([['SaveShareSettings', ['tok', 7,
            ['Enabled' => '1', 'Percent' => '25', 'Levels' => '{"1":"0","2":""}']]]], $calls);
    }

    public function testAlsoRevokeIsOnlyTrueWhenItSaysSo(): void
    {
        foreach (['1' => true, 'true' => true, 'false' => false, '0' => false, '' => false] as $sent => $meant) {
            [, $calls] = $this->request('handle', 'park/77/voidentry', ['post' => ['id' => '4', 'also_revoke' => (string)$sent]]);
            $this->assertSame([['VoidEntry', ['tok', 'park', 77, 4, $meant]]], $calls, "also_revoke=$sent");
        }
        [, $calls] = $this->request('handle', 'park/77/voidentry', ['post' => ['id' => '4']]);
        $this->assertSame(false, $calls[0][1][4]);
    }

    public function testAProfileRevokeMustBeForThatPlayersDues(): void
    {
        $post = ['dues_id' => '9', 'money' => 'keep'];
        $theirs = ['Status' => 0, 'Error' => 'Success', 'Detail' => ['MundaneId' => 502]];
        [$out, $calls] = $this->request('player', '501/revoke', ['post' => $post, 'returns' => ['GetPayment' => $theirs]]);
        $this->assertSame(4, $out['status']);
        $this->assertSame(['GetPayment'], array_column($calls, 0));

        $theirs['Detail']['MundaneId'] = 501;
        [$out, $calls] = $this->request('player', '501/revoke', ['post' => $post, 'returns' => ['GetPayment' => $theirs]]);
        $this->assertSame(0, $out['status']);
        $this->assertSame(['GetPayment', 'RevokeDues'], array_column($calls, 0));

        $no = ['Status' => 5, 'Error' => 'No authorization', 'Detail' => null];
        [$out, $calls] = $this->request('player', '501/revoke', ['post' => $post, 'returns' => ['GetPayment' => $no]]);
        $this->assertSame(5, $out['status']);
        $this->assertSame(['GetPayment'], array_column($calls, 0));
    }

    public function testErrorsKeepTheirDetail(): void
    {
        $rows = ['Status' => 4, 'Error' => 'Some of these may already be recorded.', 'Detail' => ['NeedsConfirm' => true]];
        [$out] = $this->request('handle', 'park/77/record', ['post' => ['rows' => '[]'], 'returns' => ['RecordDues' => $rows]]);
        $this->assertSame(
            ['status' => 4, 'error' => 'Some of these may already be recorded.', 'detail' => ['NeedsConfirm' => true]],
            $out
        );
    }

    /**
     * One request. Returns [the response, [[LibraryMethod, args], ...]], having checked that every
     * method called exists on the real library and takes that many arguments.
     */
    private function request(string $action, string $route, array $with = []): array
    {
        $input = $with + ['action' => $action, 'route' => $route, 'http' => 'POST', 'post' => [], 'get' => [],
            'session' => ['user_id' => 1, 'token' => 'tok'], 'returns' => []];
        $process = proc_open(
            [PHP_BINARY, ORK3_ROOT . '/tests/Support/dues_ajax_runner.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        fwrite($pipes[0], (string)json_encode($input));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($process);

        $response = json_decode($out, true);
        $recorded = json_decode($err, true);
        $this->assertIsArray($response, "Output: $out\nErrors: $err");
        $this->assertIsArray($recorded, $err);
        $calls = [];
        foreach ($recorded as [$class, $method, $args]) {
            $real = new ReflectionMethod($class, $method);
            $this->assertSame($real->getNumberOfParameters(), count($args), "$class::$method");
            $calls[] = [$method, $args];
        }
        return [$response, $calls];
    }
}
