<?php

namespace authentiqagency\nextrevalidate\records;

use craft\db\ActiveRecord;

/**
 * One call to the frontend (or a failed attempt).
 *
 * @property int $id
 * @property bool $success
 * @property int|null $statusCode
 * @property string $source request|queue|manual|console
 * @property int $attempt
 * @property string $summary
 * @property string|null $message
 * @property int $duration milliseconds
 * @property string $dateCreated
 */
class LogRecord extends ActiveRecord
{
    public const TABLE = '{{%nextrevalidate_log}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
