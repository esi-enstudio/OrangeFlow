export function subscriptionPageErrorMessage(error: unknown): string {
  if (
    error instanceof Error &&
    "status" in error &&
    error.status === 403 &&
    error.message === "This action is unauthorized."
  ) {
    return "Your House role cannot view subscriptions. Ask your House Admin to grant subscriptions.view.";
  }

  return error instanceof Error
    ? error.message
    : "Unable to load your subscription.";
}
