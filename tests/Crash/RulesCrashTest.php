<?php

namespace noneDB\Tests\Crash;

use noneDB\Tests\RegressionTestCase;

/**
 * The rules file under SIGKILL (STORAGE_FORMAT.md §5.1, DURABILITY.md §3): replaced atomically, so a process killed
 * while setRules() writes it leaves the old rules, valid and applied; a killed write a rule refused left nothing.
 */
class RulesCrashTest extends RegressionTestCase
{
    /**
     * @test
     */
    public function aSetRulesKilledBeforeItsRenameKeepsTheOldRules(): void
    {
        $db = $this->db(['shardingEnabled' => false]);
        $db->insert('c', [['e' => 'a', 'f' => 'x']]);
        $this->assertSame(['ok' => true], $db->setRules('c', ['unique' => ['e']]));
        $before = file_get_contents($this->dbPath('c', 'gen') . 'rules');
        $out = $this->runChild('$db = ' . $this->childDb(['shardingEnabled' => false]) . ';
            noneDB\Tests\Support\Testing::setFaultHook(function ($point, $context) {
                if ($point === "atomic:renaming" && substr($context["path"], -6) === "/rules") { posix_kill(getmypid(), 9); }
            });
            $db->setRules("c", ["unique" => ["f"]]);
            echo "COMPLETED";');
        $this->assertStringNotContainsString('COMPLETED', $out, 'the child was killed');
        \noneDB::clearStaticCache();
        $db = $this->db(['shardingEnabled' => false]);
        $this->assertSame($before, file_get_contents($this->dbPath('c', 'gen') . 'rules'), 'the old file, whole');
        $this->assertSame(['unique' => ['e'], 'ttl' => null, 'schema' => null], $db->getRules('c'));
        $this->assertSame(['n' => 0, 'error' => 'unique: \'e\' already holds "a"'], $db->insert('c', ['e' => 'a']));
        $this->assertSame(['n' => 1, 'keys' => [1]], $db->insert('c', ['e' => 'b', 'f' => 'x']), 'the new rule never applied');
        $this->assertTrue($db->checkIntegrity('c')['ok']);
    }
}
