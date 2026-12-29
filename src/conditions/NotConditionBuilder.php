<?php
/**
 * @package yii2-ews
 * @author Simon Karlen <simi.albi@gmail.com>
 */

namespace simialbi\yii2\ews\conditions;

use jamesiarmes\PhpEws\Type\NotType;
use Yii;
use yii\db\ExpressionInterface;

class NotConditionBuilder extends \yii\db\conditions\NotConditionBuilder
{
    /**
     * @var \simialbi\yii2\ews\QueryBuilder
     */
    protected $queryBuilder;

    /**
     * {@inheritDoc}
     * @return object|array
     * @throws \yii\base\InvalidConfigException
     */
    public function build(ExpressionInterface $expression, array &$params = []): object|array
    {
        /** @var \yii\db\conditions\NotCondition $expression */
        $operand = $expression->getCondition();
        if ($operand === '') {
            return [];
        }

        $built = $this->queryBuilder->buildCondition($operand, $params);
        if (!is_object($built)) {
            return [];
        }

        return Yii::createObject([
            'class' => NotType::class,
            $this->queryBuilder->getElementName($built) => $built
        ]);
    }
}
