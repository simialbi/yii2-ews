<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@gmail.com>
 */

namespace simialbi\yii2\ews\conditions;


use jamesiarmes\PhpEws\Type\AndType;
use jamesiarmes\PhpEws\Type\OrType;
use Yii;
use yii\db\ExpressionInterface;

class ConjunctionConditionBuilder extends \yii\db\conditions\ConjunctionConditionBuilder
{
    /**
     * @var \simialbi\yii2\ews\QueryBuilder
     */
    protected $queryBuilder;

    /**
     * {@inheritDoc}
     * @return object|object[]
     * @throws \yii\base\InvalidConfigException
     */
    public function build(ExpressionInterface $condition, array &$params = []): object|array
    {
        /** @var \yii\db\conditions\ConjunctionCondition $condition */
        $config = [];
        $elements = [];
        foreach ($condition->getExpressions() as $expression) {
            // Already built expressions are passed by the hash condition builder
            $built = is_object($expression) && !$expression instanceof ExpressionInterface
                ? $expression
                : $this->queryBuilder->buildCondition($expression, $params);

            if (!is_object($built)) {
                continue;
            }
            $elements[] = $built;
            $config[$this->queryBuilder->getElementName($built)][] = $built;
        }

        // EWS requires at least two operands
        if (count($elements) < 2) {
            return $elements[0] ?? [];
        }
        foreach ($config as $key => $value) {
            if (count($value) === 1) {
                $config[$key] = $value[0];
            }
        }
        $config['class'] = ($condition->getOperator() === 'OR') ? OrType::class : AndType::class;

        return Yii::createObject($config);
    }
}
