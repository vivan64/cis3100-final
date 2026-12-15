<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class MigrationParserTest extends TestCase
{
    public function testSqlFileIsSplitIntoStatementsAndCommentsAreDropped(): void
    {
        $sql = "-- a comment\nCREATE TABLE a (id INT);\n\n-- another\nALTER TABLE a ADD COLUMN b INT;\n";
        $this->assertSame(['CREATE TABLE a (id INT)', 'ALTER TABLE a ADD COLUMN b INT'], split_sql($sql));
    }

    public function testTheSchemaEnablesPgvectorAndCreatesTheTables(): void
    {
        $statements = split_sql((string) file_get_contents(APP_ROOT . '/db/migrations/001_schema.sql'));
        $this->assertSame('CREATE EXTENSION IF NOT EXISTS vector', $statements[0]);
        $all = implode("\n", $statements);
        foreach (['users', 'sessions', 'assets'] as $table) {
            $this->assertStringContainsString("CREATE TABLE IF NOT EXISTS {$table}", $all);
        }
    }

    public function testEmbeddingColumnsHaveTheRightSizesAndHnswIndexes(): void
    {
        $sql = (string) file_get_contents(APP_ROOT . '/db/migrations/001_schema.sql');
        $this->assertStringContainsString('text_embedding       vector(768)', $sql);
        $this->assertStringContainsString('multimodal_embedding vector(1408)', $sql);
        $this->assertSame(2, substr_count($sql, 'USING hnsw'));
    }
}
