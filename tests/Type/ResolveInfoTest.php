<?php

declare(strict_types=1);

namespace GraphQL\Tests\Type;

use GraphQL\Error\Error;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use PHPUnit\Framework\TestCase;
use function sprintf;

class ResolveInfoTest extends TestCase
{
    public function testFieldSelection() : void
    {
        $image = new ObjectType([
            'name'   => 'Image',
            'fields' => [
                'url'    => ['type' => Type::string()],
                'width'  => ['type' => Type::int()],
                'height' => ['type' => Type::int()],
            ],
        ]);

        $article = null;

        $author = new ObjectType([
            'name'   => 'Author',
            'fields' => static function () use ($image, &$article) : array {
                return [
                    'id'            => ['type' => Type::string()],
                    'name'          => ['type' => Type::string()],
                    'pic'           => [
                        'type' => $image,
                        'args' => [
                            'width'  => ['type' => Type::int()],
                            'height' => ['type' => Type::int()],
                        ],
                    ],
                    'recentArticle' => ['type' => $article],
                ];
            },
        ]);

        $reply = new ObjectType([
            'name'   => 'Reply',
            'fields' => [
                'author' => ['type' => $author],
                'body'   => ['type' => Type::string()],
            ],
        ]);

        $article = new ObjectType([
            'name'   => 'Article',
            'fields' => [
                'id'          => ['type' => Type::string()],
                'isPublished' => ['type' => Type::boolean()],
                'author'      => ['type' => $author],
                'title'       => ['type' => Type::string()],
                'body'        => ['type' => Type::string()],
                'image'       => ['type' => $image],
                'replies'     => ['type' => Type::listOf($reply)],
            ],
        ]);

        $doc                      = '
      query Test {
        article {
            author {
                name
                pic {
                    url
                    width
                }
            }
            image {
                width
                height
                ...MyImage
            }
            replies {
                body
                author {
                    id
                    name
                    pic {
                        url
                        width
                        ... on Image {
                            height
                        }
                    }
                    recentArticle {
                        id
                        title
                        body
                    }
                }
            }
        }
      }
      fragment MyImage on Image {
        url
      }
';
        $expectedDefaultSelection = [
            'author'  => true,
            'image'   => true,
            'replies' => true,
        ];
        $expectedDeepSelection    = [
            'author'  => [
                'name' => true,
                'pic'  => [
                    'url'   => true,
                    'width' => true,
                ],
            ],
            'image'   => [
                'width'  => true,
                'height' => true,
                'url'    => true,
            ],
            'replies' => [
                'body'   => true,
                'author' => [
                    'id'            => true,
                    'name'          => true,
                    'pic'           => [
                        'url'    => true,
                        'width'  => true,
                        'height' => true,
                    ],
                    'recentArticle' => [
                        'id'    => true,
                        'title' => true,
                        'body'  => true,
                    ],
                ],
            ],
        ];

        $hasCalled              = false;
        $actualDefaultSelection = null;
        $actualDeepSelection    = null;

        $blogQuery = new ObjectType([
            'name'   => 'Query',
            'fields' => [
                'article' => [
                    'type'    => $article,
                    'resolve' => static function (
                        $value,
                        $args,
                        $context,
                        ResolveInfo $info
                    ) use (
                        &$hasCalled,
                        &
                        $actualDefaultSelection,
                        &$actualDeepSelection
                    ) {
                        $hasCalled              = true;
                        $actualDefaultSelection = $info->getFieldSelection();
                        $actualDeepSelection    = $info->getFieldSelection(5);

                        return null;
                    },
                ],
            ],
        ]);

        $schema = new Schema(['query' => $blogQuery]);
        $result = GraphQL::executeQuery($schema, $doc)->toArray();

        self::assertTrue($hasCalled);
        self::assertEquals(['data' => ['article' => null]], $result);
        self::assertEquals($expectedDefaultSelection, $actualDefaultSelection);
        self::assertEquals($expectedDeepSelection, $actualDeepSelection);
    }

    public function testFieldSelectionOnScalarTypes() : void
    {
        $query = '
            query Ping {
                ping
            }
        ';

        $pingPongQuery = new ObjectType([
            'name'   => 'Query',
            'fields' => [
                'ping' => [
                    'type'    => Type::string(),
                    'resolve' => static function ($value, $args, $context, ResolveInfo $info) : string {
                        self::assertEquals([], $info->getFieldSelection());

                        return 'pong';
                    },
                ],
            ],
        ]);

        $schema = new Schema(['query' => $pingPongQuery]);
        $result = GraphQL::executeQuery($schema, $query)->toArray();

        self::assertEquals(['data' => ['ping' => 'pong']], $result);
    }

    public function testMergedFragmentsFieldSelection() : void
    {
        $image = new ObjectType([
            'name'   => 'Image',
            'fields' => [
                'url'    => ['type' => Type::string()],
                'width'  => ['type' => Type::int()],
                'height' => ['type' => Type::int()],
            ],
        ]);

        $article = null;

        $author = new ObjectType([
            'name'   => 'Author',
            'fields' => static function () use ($image, &$article) : array {
                return [
                    'id'            => ['type' => Type::string()],
                    'name'          => ['type' => Type::string()],
                    'pic'           => [
                        'type' => $image,
                        'args' => [
                            'width'  => ['type' => Type::int()],
                            'height' => ['type' => Type::int()],
                        ],
                    ],
                    'recentArticle' => ['type' => $article],
                ];
            },
        ]);

        $reply = new ObjectType([
            'name'   => 'Reply',
            'fields' => [
                'author' => ['type' => $author],
                'body'   => ['type' => Type::string()],
            ],
        ]);

        $article = new ObjectType([
            'name'   => 'Article',
            'fields' => [
                'id'          => ['type' => Type::string()],
                'isPublished' => ['type' => Type::boolean()],
                'author'      => ['type' => $author],
                'title'       => ['type' => Type::string()],
                'body'        => ['type' => Type::string()],
                'image'       => ['type' => $image],
                'replies'     => ['type' => Type::listOf($reply)],
            ],
        ]);

        $doc = '
      query Test {
        article {
            author {
                name
                pic {
                    url
                    width
                }
            }
            image {
                width
                height
                ...MyImage
            }
            ...Replies01
            ...Replies02
        }
      }
      fragment MyImage on Image {
        url
      }
      
      fragment Replies01 on Article {
        _replies012: replies {
            body
        }
      }
      fragment Replies02 on Article {
        _replies012: replies {            
            author {
                id
                name
                pic {
                    url
                    width
                    ... on Image {
                        height
                    }
                }
                recentArticle {
                    id
                    title
                    body
                }
            }
        }
       }
';

        $expectedDeepSelection = [
            'author'  => [
                'name' => true,
                'pic'  => [
                    'url'   => true,
                    'width' => true,
                ],
            ],
            'image'   => [
                'width'  => true,
                'height' => true,
                'url'    => true,
            ],
            'replies' => [
                'body'   => true, //this would be missing if not for the fix https://github.com/webonyx/graphql-php/pull/98
                'author' => [
                    'id'            => true,
                    'name'          => true,
                    'pic'           => [
                        'url'    => true,
                        'width'  => true,
                        'height' => true,
                    ],
                    'recentArticle' => [
                        'id'    => true,
                        'title' => true,
                        'body'  => true,
                    ],
                ],
            ],
        ];

        $hasCalled              = false;
        $actualDefaultSelection = null;
        $actualDeepSelection    = null;

        $blogQuery = new ObjectType([
            'name'   => 'Query',
            'fields' => [
                'article' => [
                    'type'    => $article,
                    'resolve' => static function (
                        $value,
                        $args,
                        $context,
                        ResolveInfo $info
                    ) use (
                        &$hasCalled,
                        &
                        $actualDeepSelection
                    ) {
                        $hasCalled           = true;
                        $actualDeepSelection = $info->getFieldSelection(5);

                        return null;
                    },
                ],
            ],
        ]);

        $schema = new Schema(['query' => $blogQuery]);
        $result = GraphQL::executeQuery($schema, $doc)->toArray();

        self::assertTrue($hasCalled);
        self::assertEquals(['data' => ['article' => null]], $result);
        self::assertEquals($expectedDeepSelection, $actualDeepSelection);
    }

    /**
     * @see https://github.com/webonyx/graphql-php/security/advisories/GHSA-mv4h-fwrm-xmjg
     */
    public function testFieldSelectionComputesEachFragmentOnce() : void
    {
        $selection = $this->lookAheadOnFragments(60, 'a', 'leaf', static function (ResolveInfo $info, int $depth) : array {
            return $info->getFieldSelection($depth + 1);
        });

        self::assertSame(['leaf' => true], $selection);
    }

    public function testFieldSelectionThrowsPastTheLookAheadLimit() : void
    {
        $message = $this->lookAheadOnFragments(60, 'a b', 'leaf', static function (ResolveInfo $info, int $depth) : string {
            try {
                $info->getFieldSelection($depth + 1);
            } catch (Error $error) {
                return $error->getMessage();
            }

            return 'no error';
        });

        self::assertSame('Look-ahead exceeded the maximum number of fields: 100000.', $message);
    }

    public function testFieldSelectionMergesRepeatedFields() : void
    {
        $selection = $this->lookAheadOnFragments(1, 'a', 'leaf', static function (ResolveInfo $info) : array {
            return $info->getFieldSelection(2);
        });

        self::assertSame(['leaf' => true], $selection);
    }

    /**
     * Builds fragments F0 ... F$depth where F0 selects $leaf and each next one selects the fields named in $fields,
     * each with a selection of the previous fragment, and runs $look on the resolve info of the root field.
     *
     * @return mixed
     */
    private function lookAheadOnFragments(int $depth, string $fields, string $leaf, callable $look)
    {
        $child = null;
        $child = new ObjectType([
            'name'   => 'Child',
            'fields' => static function () use (&$child) : array {
                return [
                    'leaf' => ['type' => Type::string()],
                    'a'    => ['type' => $child],
                    'b'    => ['type' => $child],
                ];
            },
        ]);

        $result = null;
        $query  = new ObjectType([
            'name'   => 'Query',
            'fields' => [
                'root' => [
                    'type'    => $child,
                    'resolve' => static function ($value, $args, $context, ResolveInfo $info) use ($look, $depth, &$result) {
                        $result = $look($info, $depth);

                        return [];
                    },
                ],
            ],
        ]);

        $document = "query { root { ...F{$depth} } } fragment F0 on Child { {$leaf} }";
        $spread   = $fields === 'a' ? '...F%d ...F%d' : 'a { ...F%d } b { ...F%d }';
        for ($i = 1; $i <= $depth; ++$i) {
            $document .= " fragment F{$i} on Child { " . sprintf($spread, $i - 1, $i - 1) . ' }';
        }

        $executionResult = GraphQL::executeQuery(new Schema(['query' => $query]), $document);
        self::assertSame([], $executionResult->errors);

        return $result;
    }
}
