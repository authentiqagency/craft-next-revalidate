<?php

namespace authentiqagency\nextrevalidate\migrations;

use authentiqagency\nextrevalidate\records\LogRecord;
use craft\db\Migration;

class Install extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->tableExists(LogRecord::TABLE)) {
            $this->createTable(LogRecord::TABLE, [
                'id' => $this->primaryKey(),
                'success' => $this->boolean()->notNull()->defaultValue(false),
                'statusCode' => $this->smallInteger()->null(),
                'source' => $this->string(20)->notNull(),
                'attempt' => $this->tinyInteger()->unsigned()->notNull()->defaultValue(1),
                'summary' => $this->string(255)->notNull()->defaultValue(''),
                'message' => $this->text()->null(),
                'duration' => $this->integer()->unsigned()->notNull()->defaultValue(0),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);

            $this->createIndex(null, LogRecord::TABLE, ['dateCreated']);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(LogRecord::TABLE);

        return true;
    }
}
