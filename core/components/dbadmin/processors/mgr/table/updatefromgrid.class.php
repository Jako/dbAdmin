<?php
/**
 * Update a record from the table
 *
 * @package dbadmin
 * @subpackage processors
 */

use Sergant210\dbAdmin\Processors\ObjectUpdateProcessor;

/**
 * Class dbAdminUpdateFromGridProcessor
 */
class dbAdminUpdateFromGridProcessor extends ObjectUpdateProcessor
{
    public $objectType = 'dbadmin.table';
    public $classKey = '';
    public $primaryKeyFields = '';
    public $permission = 'table_save';

    /** @var array|null The current primary key and the new value, if a primary key field is changed */
    protected $primaryKeyChange = null;

    /**
     * Only the edited field is saved. The row data is used to identify the
     * record and is never merged into the processor properties, so the other
     * fields of the record and the processor parameters stay untouched.
     *
     * {@inheritDoc}
     * @return boolean
     */
    public function initialize()
    {
        $row = $this->modx->fromJSON($this->getProperty('data', ''));
        $field = (string)$this->getProperty('field', '');
        if (!is_array($row) || $field === '' || !array_key_exists($field, $row)) {
            return $this->modx->lexicon('dbadmin.invalid_data');
        }
        $value = $this->getProperty('value');
        // The grid editor uses the text NULL for a NULL value
        if ($value === 'NULL') {
            $value = null;
        }
        $this->classKey = trim((string)$this->getProperty('class', ''));
        $package = strtolower(trim((string)$this->getProperty('package', '')));
        if (empty($this->classKey) || !$this->dbadmin->database->isValidPackageName($package)) {
            return $this->modx->lexicon('dbadmin.invalid_data');
        }
        $table = trim((string)$this->getProperty('table', ''));
        if (!$this->dbadmin->database->loadTableClass($this->classKey, $package, $table)) {
            return $this->modx->lexicon('dbadmin.class_err_table');
        }
        if (!$this->dbadmin->database->canChangeClassTable($this->classKey)) {
            return $this->modx->lexicon('dbadmin.table_err_core');
        }

        if (!array_key_exists($field, $this->modx->getFields($this->classKey))) {
            return $this->modx->lexicon('dbadmin.invalid_data');
        }
        $this->primaryKeyFields = $this->modx->getPK($this->classKey);
        $primaryKeys = $this->dbadmin->database->getRowPrimaryKeys($this->classKey, $row);
        if ($primaryKeys === null) {
            return $this->modx->lexicon('dbadmin.row_err_ns');
        }
        $this->object = $this->modx->getObject($this->classKey, $primaryKeys);
        if (empty($this->object)) {
            return $this->modx->lexicon('dbadmin.row_err_nf');
        }

        // Binary values are shown as hex, saving the edited text would destroy them
        $current = $this->object->get($field);
        if (is_string($current) && !mb_check_encoding($current, 'UTF-8')) {
            return $this->modx->lexicon('dbadmin.row_err_binary');
        }

        if ($value !== null) {
            $meta = $this->modx->getFieldMeta($this->classKey);
            $expected = $this->prepareValue($meta[$field] ?? [], $value);
            if ($expected !== '') {
                return $this->modx->lexicon('dbadmin.row_err_type', ['type' => $expected]);
            }
        }

        if (in_array($field, (array)$this->primaryKeyFields, true)) {
            if ($value === null || $value === '') {
                return $this->modx->lexicon('dbadmin.row_err_pk_empty');
            }
            $this->primaryKeyChange = [
                'criteria' => $primaryKeys,
                'field' => $field,
                'value' => $value,
            ];
        }

        // xPDO silently ignores NULL for a field, that doesn't allow it
        $meta = $this->modx->getFieldMeta($this->classKey);
        if ($value === null && isset($meta[$field]['null']) && !$meta[$field]['null']) {
            return $this->modx->lexicon('dbadmin.row_err_null');
        }

        // Replace (not merge) the properties, so only the edited field is set in process()
        $this->properties = [$field => $value];

        return true;
    }

    /**
     * Check and convert a value for the type of the field. xPDO silently ignores
     * or changes values, that don't match the type.
     *
     * @param array $meta The field meta of the class
     * @param mixed $value The entered value, converted if necessary
     * @return string The expected type, if the value is invalid
     */
    protected function prepareValue(array $meta, &$value): string
    {
        $type = $meta['phptype'] ?? 'string';
        $entered = trim((string)$value);
        switch ($type) {
            case 'integer':
                $unsigned = stripos($meta['attributes'] ?? '', 'unsigned') !== false;
                if (!preg_match($unsigned ? '/^\d+$/' : '/^-?\d+$/', $entered)) {
                    return $unsigned ? 'integer unsigned' : 'integer';
                }
                $value = $entered;
                break;
            case 'float':
                if (!is_numeric($entered)) {
                    return $type;
                }
                $value = $entered;
                break;
            case 'boolean':
                if ($entered !== '0' && $entered !== '1') {
                    return 'boolean (0, 1)';
                }
                $value = $entered;
                break;
            case 'date':
            case 'datetime':
            case 'timestamp':
                // A timestamp in an integer column. xPDO would save a numeric string as 0.
                if (stripos($meta['dbtype'] ?? '', 'int') !== false && ctype_digit($entered)) {
                    $value = (int)$entered;
                    break;
                }
                if (!$this->isValidDate($entered, $type === 'date')) {
                    return $type . ($type === 'date' ? ' (YYYY-MM-DD)' : ' (YYYY-MM-DD HH:MM:SS)');
                }
                $value = $entered;
                break;
            case 'json':
                if (!is_array(json_decode($entered, true))) {
                    return 'JSON';
                }
                break;
            case 'array':
                // The grid shows the serialized value, xPDO only accepts an array. No objects are created.
                $array = @unserialize($entered, ['allowed_classes' => false]);
                $hasObject = false;
                if (is_array($array)) {
                    array_walk_recursive($array, function ($item) use (&$hasObject) {
                        $hasObject = $hasObject || is_object($item);
                    });
                }
                if (!is_array($array) || $hasObject) {
                    return 'serialized array';
                }
                $value = $array;
                break;
        }
        return '';
    }

    /**
     * Check if a string is a date or a keyword for the current date.
     * @param string $value
     * @param bool $dateOnly A date without time
     * @return bool
     */
    protected function isValidDate(string $value, bool $dateOnly): bool
    {
        $keywords = $dateOnly ? $this->modx->driver->_currentDates : $this->modx->driver->_currentTimestamps;
        if (in_array($value, $keywords, true)) {
            return true;
        }
        $time = $dateOnly ? '' : '(?:[ T](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?)?';
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})' . $time . '$/', $value, $match)) {
            return false;
        }
        // The zero date of MySQL
        if ($match[1] . $match[2] . $match[3] === '00000000') {
            return $value === ($dateOnly ? '0000-00-00' : '0000-00-00 00:00:00');
        }
        return checkdate((int)$match[2], (int)$match[3], (int)$match[1]);
    }

    /**
     * {@inheritDoc}
     * @return array|string
     */
    public function process()
    {
        if ($this->primaryKeyChange === null) {
            return parent::process();
        }
        return $this->changePrimaryKey();
    }

    /**
     * Change a primary key field with an UPDATE query. xPDOObject::save() identifies the
     * record by its current primary key, so it can't change the primary key itself.
     * The references to the record in other tables are not changed.
     * @return array|string
     */
    protected function changePrimaryKey()
    {
        $criteria = $this->primaryKeyChange['criteria'];
        $field = $this->primaryKeyChange['field'];
        $value = $this->primaryKeyChange['value'];
        if ((string)$criteria[$field] === (string)$value) {
            return $this->success('');
        }
        $newKeys = array_merge($criteria, [$field => $value]);
        if ($this->modx->getCount($this->classKey, $newKeys)) {
            return $this->failure($this->modx->lexicon('dbadmin.row_err_pk_ae'));
        }
        try {
            $result = $this->modx->updateCollection($this->classKey, [$field => $value], $criteria);
        } catch (Exception $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, $e->getMessage(), '', 'dbAdminUpdateFromGridProcessor');
            $result = false;
        }
        if ($result === false) {
            return $this->failure($this->modx->lexicon('dbadmin.row_err_pk_save'));
        }
        $this->logManagerAction();
        return $this->success('');
    }
}

return 'dbAdminUpdateFromGridProcessor';
