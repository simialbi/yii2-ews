<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@gmail.com>
 */

namespace simialbi\yii2\ews\conditions;

use yii\base\NotSupportedException;
use yii\db\conditions\SimpleCondition;
use yii\db\ExpressionInterface;

/**
 * {@inheritDoc}
 */
class HashConditionBuilder extends \yii\db\conditions\HashConditionBuilder
{
    /**
     * @var \simialbi\yii2\ews\QueryBuilder
     */
    protected $queryBuilder;

    /**
     * {@inheritDoc}
     * @return array|object
     * @throws \yii\base\InvalidConfigException|NotSupportedException
     */
    public function build(ExpressionInterface $expression, array &$params = []): array|object
    {
        /** @var \yii\db\conditions\HashCondition $expression */
        $elements = [];
        foreach ($expression->getHash() as $column => $value) {
            if (is_array($value)) {
                if (empty($value)) {
                    throw new NotSupportedException('Empty value lists are not supported by EWS.');
                }
                // EWS has no "IN", so combine with "OR"
                $alternatives = ['or'];
                foreach ($value as $item) {
                    $alternatives[] = new SimpleCondition($column, '=', $item);
                }
                $elements[] = $this->queryBuilder->buildCondition($alternatives, $params);
            } else {
                $elements[] = $this->queryBuilder->buildCondition(new SimpleCondition($column, '=', $value), $params);
            }
        }

        return count($elements) === 1
            ? $elements[0]
            : $this->queryBuilder->buildCondition(array_merge(['and'], $elements), $params);
    }
}
