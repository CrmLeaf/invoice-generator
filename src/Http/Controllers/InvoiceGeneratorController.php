<?php

declare(strict_types=1);

namespace Crmleaf\Payroll\Tools\InvoiceGenerator\Http\Controllers;

use Crmleaf\Payroll\Calculators\InvoiceGenerator;
use Crmleaf\Payroll\Contracts\CalculationResult;
use Crmleaf\Payroll\Exceptions\InvalidInputException;
use Crmleaf\Payroll\Tools\InvoiceGenerator\Documents\InvoiceGeneratorDocument;
use Crmleaf\Payroll\Tools\InvoiceGenerator\Http\Requests\InvoiceGeneratorRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The whole HTTP surface of Invoice Generator: one action, one calculator call.
 *
 * A GET with no input renders the form. Anything else validates, calculates and
 * answers in the caller's preferred format. Nothing here decides anything about
 * payroll - that all lives in Crmleaf\Payroll\Calculators\InvoiceGenerator - which is why the tool can
 * be embedded, mounted at any prefix, or ignored entirely in favour of calling
 * the calculator yourself.
 */
final class InvoiceGeneratorController
{
    public function __construct(
        private readonly InvoiceGenerator $calculator,
        private readonly InvoiceGeneratorDocument $document,
    ) {
    }

    public function __invoke(InvoiceGeneratorRequest $request): JsonResponse|Response|View
    {
        if (!$request->submitted()) {
            return $this->view($request, null);
        }

        try {
            $result = $this->calculator->calculate(...$request->payload());
        } catch (InvalidInputException $e) {
            // A statutory *ineligibility* is never an exception - the calculator
            // returns a zero result and explains itself. Landing here means the
            // input was genuinely unusable, so 422 is the honest answer.
            if ($request->expectsJson()) {
                return new JsonResponse([
                    'tool' => 'invoice-generator',
                    'message' => $e->getMessage(),
                ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->view($request, null, $e->getMessage());
        }

        if ($request->wantsDocument()) {
            return $this->document->download($result, $request->documentFilename());
        }

        if ($request->expectsJson()) {
            return new JsonResponse([
                'tool' => 'invoice-generator',
                'input' => $request->validated(),
                'data' => $result->toArray(),
                'explain' => $result->explain(),
                'working' => $result->steps(),
                'citations' => $result->citations(),
            ]);
        }

        return $this->view($request, $result);
    }

    private function view(InvoiceGeneratorRequest $request, ?CalculationResult $result, ?string $error = null): View
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = app('config');

        return view('invoice-generator::invoice-generator', [
            'result' => $result,
            'error' => $error,
            'input' => $request->submitted() ? $request->validated() : [],
            'defaults' => (array) $config->get('invoice-generator.defaults', []),
            'title' => (string) $config->get('invoice-generator.view.title', 'Invoice Generator'),
            'action' => $request->url(),
        ]);
    }
}
