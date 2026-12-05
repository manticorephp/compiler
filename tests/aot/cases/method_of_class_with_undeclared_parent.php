<?php
// @allow-undefined-traps
// a method of a class whose parent nothing declares (Translator over an absent symfony/translation) is never run
if ($argc > 9) {
    final class Translator extends Absent\Translation\Translator {
        public function warmUp(array $locales): array {
            foreach (array_unique($locales) as $locale) {
                if (isset($this->catalogues[$locale])) {
                    unset($this->catalogues[$locale]);
                }
                $this->loadCatalogue($locale);
            }
            return [];
        }
    }
    (new Translator())->warmUp(['en']);
}
echo "ok\n";
