<?php

namespace Zipavlin\Redline\Mcp\Concerns;

use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Laravel\Mcp\Support\ValidationMessages;
use Zipavlin\Redline\Exceptions\ForbiddenAction;
use Zipavlin\Redline\Exceptions\InvalidStatusTransition;

/**
 * How the Actions layer's failures surface as actionable tool errors.
 */
trait CanMapActionErrors
{
    use HasCaller;

    /**
     * @param  callable(): Response  $run
     */
    protected function mapFailures(callable $run): Response
    {
        try {
            return $run();
        } catch (InvalidStatusTransition $exception) {
            return Response::error($exception->actionableMessage());
        } catch (ForbiddenAction $exception) {
            return Response::error($exception->getMessage());
        } catch (ValidationException $exception) {
            return Response::error(ValidationMessages::from($exception));
        }
    }
}
