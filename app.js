document.addEventListener("DOMContentLoaded", () => {
  const copyBtn = document.getElementById("copyBtn");
  const cqlCode = document.getElementById("cqlCode");

  if (copyBtn && cqlCode) {
    copyBtn.addEventListener("click", async () => {
      const content = cqlCode.textContent || "";
      try {
        await navigator.clipboard.writeText(content);
        const original = copyBtn.textContent;
        copyBtn.textContent = "¡Copiado!";
        setTimeout(() => {
          copyBtn.textContent = original;
        }, 1200);
      } catch {
        const helper = document.createElement("textarea");
        helper.value = content;
        document.body.appendChild(helper);
        helper.select();
        document.execCommand("copy");
        helper.remove();
      }
    });
  }
});