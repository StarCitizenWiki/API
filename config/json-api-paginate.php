<?php

return [

    'max_results' => 200,

    'default_size' => 30,

    'number_parameter' => 'number',

    'size_parameter' => 'size',

    'cursor_parameter' => 'cursor',

    'method_name' => 'jsonPaginate',

    /*
     * If you only need to display Next and Previous links, you may use
     * simple pagination to perform a more efficient query.
     */
    'use_simple_pagination' => false,

    /*
     * If you want to use cursor pagination, set this to true.
     * This would override use_simple_pagination.
     */
    'use_cursor_pagination' => false,

    /*
     * use simpleFastPaginate() or fastPaginate from https://github.com/aarondfrancis/fast-paginate
     * use may installed it via `composer require aaronfrancis/fast-paginate`
     */
    'use_fast_pagination' => false,

    'base_url' => null,

    'pagination_parameter' => 'page',
];
