// Tells whether an async answer still belongs to the form it was started for.
// The key alone (e.g. an id) is not enough: after A -> B -> A it is the same again, but the form is a new one.
export function createStaleGuard(getKey) {
  let generation = 0;

  return {
    // The form was replaced or left: everything started before is stale.
    next() {
      generation += 1;
    },

    // Call before the first await; the returned function says whether the form is still the same.
    capture() {
      const startedGeneration = generation;
      const startedKey = getKey();

      return () => generation === startedGeneration && getKey() === startedKey;
    },
  };
}
