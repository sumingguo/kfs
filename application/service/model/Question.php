<?php
/**
 * Created by PhpStorm.
 * User: Andy
 * Date: 2020/4/10
 * Time: 11:21
 */

namespace app\service\model;

use think\Model;

class Question extends Model
{
    protected $table = 'wolive_question';

    public static function getList()
    {
		$langs = config('lang');
		$where = [];
		$limit = input('get.limit');

		if (input('get.pid')){
			$where['a.pid'] = input('get.pid');  // 添加表别名前缀
		} else {
			// 如果没有传入pid参数，则获取pid不等于0的记录
			$where['a.pid'] = ['neq', 0];  // 添加表别名前缀
		}

		if ($question = input('get.question')) $where['a.question'] =  ['like', '%'.$question.'%'];
		if ($lang = input('get.lang')) $where['a.lang'] = $lang;
		$where['a.business_id'] = $_SESSION['Msg']['business_id'];  // 添加表别名前缀

		$list = self::alias('a')
			->join('wolive_question b', 'a.pid = b.qid', 'LEFT')
			->field('a.*, b.question as category_name')
			->order('a.qid', 'desc')
			->where($where)
			->paginate($limit)
			->each(function($item)use($langs){
				$item['lang'] = $langs[$item['lang']];
				return $item;
			});
		return ['code' => 0, 'data' => $list->items(), 'count' => $list->total(), 'limit' => $limit];
    }
}