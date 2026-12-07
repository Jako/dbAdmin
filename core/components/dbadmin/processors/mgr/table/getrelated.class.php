<?php
/**
 * Get the related records, that are removed with a record
 *
 * @package dbadmin
 * @subpackage processors
 */

require_once __DIR__ . '/removerow.class.php';

/**
 * Class dbAdminRelatedTableRowsProcessor
 *
 * The record is identified and checked like in the remove processor.
 */
class dbAdminRelatedTableRowsProcessor extends dbAdminRemoveTableRowProcessor
{
    /**
     * {@inheritDoc}
     * @return array|string
     */
    public function process()
    {
        $counts = [];
        $visited = [$this->getObjectKey($this->object) => true];
        $this->countComposites($this->object, $counts, $visited);

        $related = [];
        foreach ($counts as $class => $count) {
            $related[] = $class . ' (' . $count . ')';
        }
        return $this->success('', ['related' => implode(', ', $related)]);
    }

    /**
     * Count the composite objects of an object recursively, they are removed
     * by xPDOObject::remove() with the object.
     *
     * @param xPDOObject $object
     * @param array $counts The counts keyed by class
     * @param array $visited The already counted objects
     * @return void
     */
    protected function countComposites($object, array &$counts, array &$visited)
    {
        foreach ($object->_composites as $alias => $composite) {
            if ($composite['cardinality'] === 'many') {
                $children = $object->getMany($alias);
            } else {
                $child = $object->getOne($alias);
                $children = $child ? [$child] : [];
            }
            foreach ($children as $child) {
                $key = $this->getObjectKey($child);
                if (!isset($visited[$key])) {
                    $visited[$key] = true;
                    $counts[$composite['class']] = ($counts[$composite['class']] ?? 0) + 1;
                    $this->countComposites($child, $counts, $visited);
                }
            }
        }
    }

    /**
     * @param xPDOObject $object
     * @return string
     */
    protected function getObjectKey($object): string
    {
        return get_class($object) . ':' . json_encode($object->getPrimaryKey());
    }
}

return 'dbAdminRelatedTableRowsProcessor';
