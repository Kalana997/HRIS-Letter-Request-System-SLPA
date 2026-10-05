<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use MongoDB\BSON\Regex;
use MongoDB\Driver\Exception\RuntimeException as MongoException;
use MongoDB\Operation\FindOneAndUpdate;
use RuntimeException;

class LetterRequestTrackingService
{
    public function next(int $year): string
    {
        $connection = DB::connection('mongodb');
        $prefix = 'LR-'.$year.'-';
        $maximum = $connection->getCollection('letter_requests')->aggregate([
            ['$match' => ['tracking_id' => new Regex('^'.$prefix.'[0-9]+$')]],
            ['$project' => ['sequence' => ['$convert' => [
                'input' => ['$substrBytes' => ['$tracking_id', strlen($prefix), ['$subtract' => [['$strLenBytes' => '$tracking_id'], strlen($prefix)]]]],
                'to' => 'long', 'onError' => 0, 'onNull' => 0,
            ]]]],
            ['$group' => ['_id' => null, 'sequence' => ['$max' => '$sequence']]],
        ])->toArray();
        $existingMaximum = (int) ($maximum[0]['sequence'] ?? 0);
        $collection = $connection->getCollection('counters');

        /** The counter's built-in unique _id serializes concurrent allocations, including first use. */
        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $counter = $collection->findOneAndUpdate(
                    ['_id' => 'letter_requests:'.$year],
                    [['$set' => ['sequence' => ['$add' => [
                        ['$max' => [['$ifNull' => ['$sequence', 0]], $existingMaximum]], 1,
                    ]]]]],
                    ['upsert' => true, 'returnDocument' => FindOneAndUpdate::RETURN_DOCUMENT_AFTER],
                );

                return $prefix.str_pad((string) $counter['sequence'], 6, '0', STR_PAD_LEFT);
            } catch (MongoException $exception) {
                if ($exception->getCode() !== 11000 || $attempt === 4) {
                    throw $exception;
                }
            }
        }

        throw new RuntimeException('Unable to allocate a tracking ID.');
    }
}
