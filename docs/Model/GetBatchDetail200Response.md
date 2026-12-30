# # GetBatchDetail200Response

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**batchName** | **string** | Batch name |
**batchFileStatus** | **string** | Status of batch file import |
**createDate** | **\DateTime** | The date when the batch was created | [optional]
**combined** | **bool** | Combined payments | [optional]
**errorCode** | **string** | Error code in case batch file import failed (major ERROR only) | [optional]
**errorDescription** | **string** | Error description in case batch file import failed (major ERROR only) | [optional]
**batchItems** | [**\VitexSoftware\Raiffeisenbank\Model\GetBatchDetail200ResponseBatchItemsInner[]**](GetBatchDetail200ResponseBatchItemsInner.md) |  | [optional]

[[Back to Model list]](../../README.md#models) [[Back to API list]](../../README.md#endpoints) [[Back to README]](../../README.md)
