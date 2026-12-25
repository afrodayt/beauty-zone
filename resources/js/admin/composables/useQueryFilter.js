import { ref, watch } from "vue";
import { useRoute, useRouter } from "vue-router";

/*
 * A list filter kept in the address (?status=NEW), so links, the menu, back/forward and a reload all agree with it.
 * onChange runs once per change, whoever made it: the page or the address. An unknown value means no filter.
 */
export function useQueryFilter(name, allowed, onChange) {
  const route = useRoute();
  const router = useRouter();
  const { path } = route;

  const fromRoute = () => (allowed.includes(route.query[name]) ? route.query[name] : "");
  const value = ref(fromRoute());

  watch(
    () => route.query[name],
    () => {
      // Another page has its own query; a change made by set() has been handled there.
      if (route.path === path && value.value !== fromRoute()) {
        value.value = fromRoute();
        onChange();
      }
    }
  );

  // Always navigates: going to the current address does nothing but cancels an unfinished earlier change.
  function set(next) {
    value.value = next;
    router.push({ path, query: { ...route.query, [name]: next || undefined } });
    onChange();
  }

  return { value, set };
}
